<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\GzipWriter;
use Manggcen\ManggdbBackup\Support\StreamingProcess;

class PostgresDumper implements Dumper
{
    public function __construct(
        private readonly string $binary,
        private readonly string $version,
        private readonly DumpOptions $options,
    ) {
    }

    public function notes(): array
    {
        return [];
    }

    public function description(): string
    {
        return "{$this->version} ({$this->binary})";
    }

    public function dump(DatabaseConfig $db, string $gzPath): void
    {
        $args = [
            $this->binary,
            '--host='.($db->socket ?? $db->host),
            '--username='.$db->username,
            '--dbname='.$db->database,
            '--format=plain',
            '--encoding=UTF8',
            // Restore ke server/user lain tidak gagal karena pemilik objek berbeda.
            '--no-owner',
            '--no-privileges',
        ];

        if ($db->port) {
            $args[] = '--port='.$db->port;
        }

        foreach ($this->options->excludeTables as $table) {
            $args[] = '--exclude-table='.$table;
        }

        foreach ($this->options->schemaOnlyTables as $table) {
            $args[] = '--exclude-table-data='.$table;
        }

        // Password lewat env, bukan argumen, supaya tidak terlihat di `ps`.
        $env = ['PGPASSWORD' => $db->password];
        if ($db->sslmode) {
            $env['PGSSLMODE'] = $db->sslmode;
        }

        $writer = new GzipWriter($gzPath, $this->options->compressionLevel);
        [$exitCode, $stderr] = StreamingProcess::run(
            $args,
            $env,
            fn (string $chunk) => $writer->write($chunk),
            $this->options->timeout,
        );
        $writer->close();

        if ($exitCode !== 0) {
            throw new BackupException("pg_dump gagal (kode {$exitCode}): ".mb_substr($stderr, 0, 1500));
        }
    }
}
