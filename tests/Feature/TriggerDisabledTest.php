<?php

namespace Manggcen\ManggdbBackup\Tests\Feature;

use Manggcen\ManggdbBackup\Tests\TestCase;

class TriggerDisabledTest extends TestCase
{
    public function test_route_does_not_exist_without_a_long_token(): void
    {
        $this->get('/manggdb-backup-trigger/apa-saja')->assertNotFound();
    }
}
