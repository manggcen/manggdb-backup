<?php

namespace Manggcen\ManggdbBackup\Commands;

use Illuminate\Console\Command;
use Manggcen\ManggdbBackup\Support\Settings;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dasar semua perintah manggdb-backup: pengaturan dari panel (database) dimuat sebelum perintah
 * berjalan, jadi tidak membebani request aplikasi biasa.
 */
abstract class PackageCommand extends Command
{
    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);

        $this->laravel->make(Settings::class)->apply();
    }
}
