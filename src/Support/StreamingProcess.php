<?php

namespace Manggcen\ManggdbBackup\Support;

use Manggcen\ManggdbBackup\Exceptions\BackupException;

/**
 * Menjalankan program tanpa shell (perintah berupa array, jadi tidak ada masalah escaping)
 * dan mengalirkan stdout per potongan ke callback. Dump database bisa berukuran GB, jadi
 * output tidak pernah ditampung utuh di memori.
 */
final class StreamingProcess
{
    public static function canRun(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env  Variabel tambahan (digabung dengan env proses ini).
     * @param  callable(string): void  $onOutput
     * @return array{0: int, 1: string} [exit code, stderr]
     */
    public static function run(array $command, array $env, callable $onOutput, int $timeout = 0): array
    {
        if (! self::canRun()) {
            throw new BackupException('Fungsi PHP proc_open dimatikan di server ini, jadi program dump tidak bisa dijalankan.');
        }

        $stderr = tmpfile();
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => $stderr,
        ];

        $environment = null;
        if ($env !== []) {
            $current = getenv();
            $environment = array_merge(is_array($current) ? $current : [], $env);
        }

        $process = @proc_open($command, $descriptors, $pipes, null, $environment);
        if (! is_resource($process)) {
            fclose($stderr);
            throw new BackupException('Gagal menjalankan '.basename($command[0]).'.');
        }

        fclose($pipes[0]);
        $stdout = $pipes[1];
        $startedAt = time();

        try {
            while (true) {
                $read = [$stdout];
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, 1);

                if ($ready > 0) {
                    $chunk = fread($stdout, 1 << 16);
                    if ($chunk !== false && $chunk !== '') {
                        $onOutput($chunk);
                    } elseif (feof($stdout)) {
                        break;
                    }
                }

                if ($timeout > 0 && time() - $startedAt > $timeout) {
                    proc_terminate($process, 9);
                    throw new BackupException(basename($command[0])." dihentikan karena melewati batas waktu {$timeout} detik.");
                }
            }
        } catch (\Throwable $e) {
            @proc_terminate($process, 9);
            fclose($stdout);
            proc_close($process);
            fclose($stderr);
            throw $e;
        }

        fclose($stdout);
        $exitCode = proc_close($process);

        rewind($stderr);
        $errorOutput = trim((string) stream_get_contents($stderr));
        fclose($stderr);

        return [$exitCode, $errorOutput];
    }

    /**
     * Jalankan program dan kirim data ke stdin-nya (dipakai restore: SQL dialirkan ke mysql/psql).
     * stdout dan stderr ditampung di file sementara supaya tidak ada pipe yang macet.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @param  iterable<string>  $input
     * @return array{0: int, 1: string, 2: string} [exit code, stdout, stderr]
     */
    public static function feed(array $command, array $env, iterable $input, int $timeout = 0): array
    {
        if (! self::canRun()) {
            throw new BackupException('Fungsi PHP proc_open dimatikan di server ini, jadi program database tidak bisa dijalankan.');
        }

        $stdout = tmpfile();
        $stderr = tmpfile();

        $environment = null;
        if ($env !== []) {
            $current = getenv();
            $environment = array_merge(is_array($current) ? $current : [], $env);
        }

        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes, null, $environment);
        if (! is_resource($process)) {
            fclose($stdout);
            fclose($stderr);
            throw new BackupException('Gagal menjalankan '.basename($command[0]).'.');
        }

        $startedAt = time();

        try {
            foreach ($input as $chunk) {
                // Program berhenti lebih awal (mis. error SQL): sisa input tidak perlu dikirim.
                if (@fwrite($pipes[0], $chunk) === false) {
                    break;
                }

                if ($timeout > 0 && time() - $startedAt > $timeout) {
                    throw new BackupException(basename($command[0])." dihentikan karena melewati batas waktu {$timeout} detik.");
                }
            }
        } catch (\Throwable $e) {
            @fclose($pipes[0]);
            @proc_terminate($process, 9);
            proc_close($process);
            fclose($stdout);
            fclose($stderr);
            throw $e;
        }

        @fclose($pipes[0]);
        $exitCode = proc_close($process);

        rewind($stdout);
        rewind($stderr);
        $output = (string) stream_get_contents($stdout);
        $errorOutput = trim((string) stream_get_contents($stderr));
        fclose($stdout);
        fclose($stderr);

        return [$exitCode, $output, $errorOutput];
    }

    /** @param list<string> $command */
    public static function capture(array $command, int $timeout = 30): ?string
    {
        $output = '';

        try {
            [$exitCode] = self::run($command, [], function (string $chunk) use (&$output) {
                $output .= $chunk;
            }, $timeout);
        } catch (BackupException) {
            return null;
        }

        return $exitCode === 0 ? trim($output) : null;
    }
}
