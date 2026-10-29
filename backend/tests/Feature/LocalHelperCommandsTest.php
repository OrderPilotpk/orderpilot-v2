<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The local helper commands write to the database and call the bot, so they must refuse to run anywhere
 * but a developer machine with an isolated "local-dev" SQLite file. The test suite itself is neither.
 */
class LocalHelperCommandsTest extends TestCase
{
    public function test_dashboard_user_refuses_outside_local(): void
    {
        $this->artisan('local:dashboard-user')
            ->expectsOutputToContain('APP_ENV must be "local"')
            ->assertFailed();
    }

    public function test_chat_refuses_outside_local(): void
    {
        $this->artisan('local:chat', ['text' => 'hello'])
            ->expectsOutputToContain('APP_ENV must be "local"')
            ->assertFailed();
    }

    public function test_both_refuse_a_local_environment_that_is_not_the_isolated_file(): void
    {
        $this->app['env'] = 'local';

        $this->artisan('local:dashboard-user')
            ->expectsOutputToContain('"local-dev"')
            ->assertFailed();
        $this->artisan('local:chat', ['text' => 'hello'])
            ->expectsOutputToContain('"local-dev"')
            ->assertFailed();
    }
}
