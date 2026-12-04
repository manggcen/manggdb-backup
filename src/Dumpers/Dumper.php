<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Manggcen\ManggdbBackup\Support\DatabaseConfig;

interface Dumper
{
    /** Tulis dump database ke $gzPath, terkompres gzip. */
    public function dump(DatabaseConfig $db, string $gzPath): void;

    /** Keterangan singkat untuk log, mis. "pg_dump 17.11 (/usr/bin/pg_dump)". */
    public function description(): string;
}
