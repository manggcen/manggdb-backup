<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

class PostgresBackupTest extends DatabaseBackupTestCase
{
    protected function connectionName(): string
    {
        return 'pg_test';
    }

    protected function verifyConnectionName(): string
    {
        return 'pg_verify';
    }
}
