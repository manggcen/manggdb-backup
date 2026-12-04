<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

class MysqlBackupTest extends DatabaseBackupTestCase
{
    protected function connectionName(): string
    {
        return 'mysql_test';
    }

    protected function verifyConnectionName(): string
    {
        return 'mysql_verify';
    }
}
