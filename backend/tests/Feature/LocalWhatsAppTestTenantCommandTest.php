<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The local-only tenant command must never touch a shared database, and must give a
 * repeatable result in the isolated local-dev one.
 */
class LocalWhatsAppTestTenantCommandTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        DB::purge('local_dev_test');
        if ($this->dir !== null) {
            @unlink($this->dir.'/local-dev.sqlite');
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    /** Points the app at a fresh, migrated SQLite file whose path contains "local-dev". */
    private function isolatedLocalDatabase(): void
    {
        $this->dir = sys_get_temp_dir().'/op-local-dev-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        Config::set('database.connections.local_dev_test', ['driver' => 'sqlite', 'database' => $this->dir.'/local-dev.sqlite', 'prefix' => '', 'foreign_key_constraints' => true]);
        Config::set('database.default', 'local_dev_test');
        DB::purge('local_dev_test');
        touch($this->dir.'/local-dev.sqlite');
        Artisan::call('migrate', ['--database' => 'local_dev_test', '--force' => true]);
        $this->app['env'] = 'local';
    }

    public function test_it_refuses_outside_the_local_environment(): void
    {
        $this->artisan('local:whatsapp-test-tenant')->expectsOutputToContain('APP_ENV must be "local"')->assertFailed();
    }

    public function test_the_bedrock_check_refuses_outside_the_local_environment(): void
    {
        $this->artisan('local:bedrock-check')->expectsOutputToContain('APP_ENV must be "local"')->assertFailed();
    }

    public function test_it_refuses_a_database_that_is_not_the_isolated_local_dev_one(): void
    {
        $this->app['env'] = 'local';

        // The guard runs before anything is read or written, so no tables are needed to prove it.
        $this->artisan('local:whatsapp-test-tenant')->expectsOutputToContain('isolated SQLite file whose path contains "local-dev"')->assertFailed();
    }

    public function test_it_creates_one_tenant_links_the_number_and_is_repeatable(): void
    {
        $this->isolatedLocalDatabase();
        putenv('LOCAL_META_ACCESS_TOKEN=local-test-token');
        $_ENV['LOCAL_META_ACCESS_TOKEN'] = 'local-test-token';

        try {
            $this->artisan('local:whatsapp-test-tenant', ['--phone-number-id' => 'pnid_local_1', '--waba-id' => 'waba_local_1'])->assertSuccessful();
            $this->artisan('local:whatsapp-test-tenant')->assertSuccessful();
        } finally {
            putenv('LOCAL_META_ACCESS_TOKEN');
            unset($_ENV['LOCAL_META_ACCESS_TOKEN']);
        }

        $this->assertSame(1, Business::where('slug', 'local-dev-karachi-grill')->count());
        $connection = WhatsAppConnection::sole();
        $this->assertSame('meta_cloud', $connection->transport);
        $this->assertSame('pnid_local_1', $connection->meta_phone_number_id);
        $this->assertSame('waba_local_1', $connection->meta_waba_id);
        $this->assertSame('connected', $connection->status);
        $this->assertSame('local-test-token', $connection->meta_access_token);
        $this->assertNotSame('local-test-token', DB::table('whatsapp_connections')->value('meta_access_token'), 'The token is stored encrypted.');
        $this->assertTrue(Business::where('slug', 'local-dev-karachi-grill')->first()->hasFeature('meta_cloud_api'));
    }

    public function test_hours_can_be_closed_and_reopened(): void
    {
        $this->isolatedLocalDatabase();

        $this->artisan('local:whatsapp-test-tenant', ['--hours' => 'closed'])->assertSuccessful();
        $business = Business::where('slug', 'local-dev-karachi-grill')->firstOrFail();
        $this->assertSame(0, BusinessHour::where('business_id', $business->id)->where('is_closed', false)->count());

        $this->artisan('local:whatsapp-test-tenant', ['--hours' => 'open'])->assertSuccessful();
        $this->assertSame(0, BusinessHour::where('business_id', $business->id)->where('is_closed', true)->count());

        $this->artisan('local:whatsapp-test-tenant', ['--hours' => 'sometimes'])->expectsOutputToContain('--hours must be')->assertFailed();
    }
}
