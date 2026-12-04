<?php

namespace Manggcen\ManggdbBackup\Dumpers;

final class DumpOptions
{
    /**
     * @param  list<string>  $excludeTables
     * @param  list<string>  $schemaOnlyTables
     */
    public function __construct(
        public readonly array $excludeTables = [],
        public readonly array $schemaOnlyTables = [],
        public readonly int $timeout = 3600,
        public readonly int $compressionLevel = 6,
    ) {
    }

    public static function fromConfig(): self
    {
        $exclude = array_values((array) config('manggdb-backup.exclude_tables', []));

        return new self(
            excludeTables: $exclude,
            // Tabel yang dikecualikan penuh tidak perlu ikut struktur-saja.
            schemaOnlyTables: array_values(array_diff((array) config('manggdb-backup.schema_only_tables', []), $exclude)),
            timeout: (int) config('manggdb-backup.timeout', 3600),
            compressionLevel: (int) config('manggdb-backup.compression_level', 6),
        );
    }
}
