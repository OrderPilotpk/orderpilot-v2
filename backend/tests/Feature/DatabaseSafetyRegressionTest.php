<?php

namespace Tests\Feature;

use Tests\TestCase;

class DatabaseSafetyRegressionTest extends TestCase
{
    public function test_phpunit_isolated_database_and_local_database_safety_documentation_remain_configured(): void
    {
        $phpunit = file_get_contents(base_path('phpunit.xml'));
        $safety = file_get_contents(dirname(base_path()).'/docs/LOCAL_DATABASE_SAFETY.md');

        $this->assertStringContainsString('<env name="DB_CONNECTION" value="sqlite" force="true"/>', $phpunit);
        $this->assertStringContainsString('<env name="DB_DATABASE" value=":memory:" force="true"/>', $phpunit);
        $this->assertStringContainsString('database/database.sqlite', $safety);
        $this->assertStringContainsString('migrate:fresh', $safety);
        $this->assertStringContainsString('db:wipe', $safety);
    }
}
