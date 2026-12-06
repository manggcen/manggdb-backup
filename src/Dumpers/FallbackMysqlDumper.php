<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Manggcen\ManggdbBackup\Exceptions\ClientIncompatibleException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;

/**
 * Mode auto: pakai mysqldump/mariadb-dump, tetapi bila programnya tidak bisa login ke server
 * (klien tidak cocok), dump diulang dengan PHP murni dalam backup yang sama.
 */
class FallbackMysqlDumper implements Dumper
{
    private ?string $fallbackReason = null;

    public function __construct(
        private readonly MysqlDumper $binary,
        private readonly PhpMysqlDumper $php,
    ) {
    }

    public function description(): string
    {
        return $this->fallbackReason === null
            ? $this->binary->description()
            : $this->php->description().', karena '.$this->fallbackReason;
    }

    public function notes(): array
    {
        return $this->fallbackReason === null ? $this->binary->notes() : $this->php->notes();
    }

    public function dump(DatabaseConfig $db, string $gzPath): void
    {
        try {
            $this->binary->dump($db, $gzPath);
        } catch (ClientIncompatibleException $e) {
            $this->fallbackReason = $this->binary->programName().' tidak bisa login ke server';
            @unlink($gzPath);
            $this->php->dump($db, $gzPath);
        }
    }

    public function binary(): MysqlDumper
    {
        return $this->binary;
    }
}
