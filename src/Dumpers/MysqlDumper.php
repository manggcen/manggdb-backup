<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Illuminate\Support\Facades\DB;
use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Exceptions\ClientIncompatibleException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\DefinerFilter;
use Manggcen\ManggdbBackup\Support\MysqlOptionFile;
use Manggcen\ManggdbBackup\Support\GzipWriter;
use Manggcen\ManggdbBackup\Support\StreamingProcess;

class MysqlDumper implements Dumper
{
    /** @var list<string> */
    private array $notes = [];

    public function __construct(
        private readonly string $binary,
        private readonly string $version,
        private readonly DumpOptions $options,
    ) {
    }

    public function description(): string
    {
        return "{$this->version} ({$this->binary})";
    }

    public function notes(): array
    {
        return $this->notes;
    }

    public function programName(): string
    {
        return basename($this->binary);
    }

    /**
     * Login sungguhan tanpa mengambil data, untuk manggdb-backup:check.
     *
     * @throws BackupException
     */
    public function probe(DatabaseConfig $db): void
    {
        $defaultsFile = MysqlOptionFile::create($db);

        try {
            $args = $this->baseArguments($defaultsFile);
            array_push($args, '--no-data', '--no-create-info', '--skip-routines', '--skip-triggers', $db->database);
            $this->runDump($args, fn () => null);
        } finally {
            @unlink($defaultsFile);
        }
    }

    public function dump(DatabaseConfig $db, string $gzPath): void
    {
        $defaultsFile = MysqlOptionFile::create($db);
        $writer = new GzipWriter($gzPath, $this->options->compressionLevel);
        $this->notes = [];

        try {
            $skipped = array_merge($this->options->excludeTables, $this->options->schemaOnlyTables);
            $args = $this->baseArguments($defaultsFile);
            // mysqldump menulis EVENT setelah data; bila hak EVENT tidak ada, dump gagal di
            // akhir. Jadi dicek dulu, dan EVENT dilewati dengan catatan di riwayat.
            if ($this->canReadEvents($db)) {
                $args[] = '--events';
            } else {
                $this->notes[] = 'EVENT tidak ikut dibackup karena user database tidak punya hak EVENT.';
            }
            foreach ($skipped as $table) {
                $args[] = "--ignore-table={$db->database}.{$table}";
            }
            $args[] = $db->database;
            $this->runFiltered($args, $writer);

            $schemaOnly = $this->existingTables($db, $this->options->schemaOnlyTables);
            if ($schemaOnly !== []) {
                $args = $this->baseArguments($defaultsFile);
                $args[] = '--no-data';
                $args[] = $db->database;
                array_push($args, ...$schemaOnly);
                $this->runFiltered($args, $writer);
            }

            $writer->close();
        } finally {
            @unlink($defaultsFile);
        }
    }

    /** @return list<string> */
    private function baseArguments(string $defaultsFile): array
    {
        return [
            $this->binary,
            // Harus argumen pertama.
            "--defaults-extra-file={$defaultsFile}",
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            // Bawaan klien MariaDB 16 MB: baris BLOB yang lebih besar membuat dump putus (error 2013).
            '--max-allowed-packet=1G',
        ];
    }

    /**
     * Dump dengan DEFINER dibuang, sama seperti dump PHP.
     *
     * @param  list<string>  $args
     */
    private function runFiltered(array $args, GzipWriter $writer): void
    {
        $filter = new DefinerFilter();
        $this->runDump($args, fn (string $chunk) => $writer->write($filter->push($chunk)));
        $writer->write($filter->finish());
    }

    /**
     * @param  list<string>  $args
     * @param  GzipWriter|callable(string): mixed  $writer
     */
    private function runDump(array $args, GzipWriter|callable $writer): void
    {
        $write = $writer instanceof GzipWriter ? fn (string $chunk) => $writer->write($chunk) : $writer;

        // Tanpa SET @@GLOBAL.GTID_PURGED di file, supaya bisa di-restore ke server lain.
        // mysqldump MariaDB tidak mengenal opsi ini, jadi dicoba ulang tanpanya.
        $extra = ['--set-gtid-purged=OFF'];

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $command = $args;
            array_splice($command, 2, 0, $extra);
            [$exitCode, $stderr] = StreamingProcess::run($command, [], $write, $this->options->timeout);

            if ($exitCode === 0) {
                return;
            }

            // Kedua error ini muncul sebelum data apa pun ditulis, jadi aman diulang.
            if (str_contains($stderr, 'set-gtid-purged') && in_array('--set-gtid-purged=OFF', $extra, true)) {
                $extra = array_values(array_diff($extra, ['--set-gtid-purged=OFF']));

                continue;
            }
            if (str_contains($stderr, 'column_statistics') && ! in_array('--column-statistics=0', $extra, true)) {
                $extra[] = '--column-statistics=0';

                continue;
            }

            break;
        }

        $message = basename($this->binary)." gagal (kode {$exitCode}): ".mb_substr($stderr, 0, 1500);

        if (ClientIncompatibleException::matches($stderr)) {
            throw new ClientIncompatibleException($message.' '.ClientIncompatibleException::HINT);
        }

        throw new BackupException($message);
    }

    private function canReadEvents(DatabaseConfig $db): bool
    {
        try {
            DB::connection($db->connection)->select('SHOW EVENTS');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * mysqldump gagal bila tabel yang disebut tidak ada, jadi saring dulu.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function existingTables(DatabaseConfig $db, array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        $existing = array_map(
            fn ($row) => (string) ((array) $row)['name'],
            DB::connection($db->connection)->select(
                'select table_name as name from information_schema.tables where table_schema = ? and table_type = ?',
                [$db->database, 'BASE TABLE'],
            ),
        );

        return array_values(array_intersect($tables, $existing));
    }
}
