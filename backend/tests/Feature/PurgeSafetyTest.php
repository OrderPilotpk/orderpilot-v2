<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\User;
use App\Models\WalletReservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\Support\SuperAdminStepUp;
use Tests\TestCase;

/** DB-005: purging tenants must be hard to do by accident. */
class PurgeSafetyTest extends TestCase
{
    use SuperAdminStepUp;
    use RefreshDatabase;

    private ?User $adminUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= $this->withTwoFactor(User::factory()->create(['is_superadmin' => true]));
    }

    private function code(): string
    {
        return $this->freshCode($this->admin());
    }

    private function business(): Business
    {
        return Business::create(['name' => 'Purge Me', 'slug' => 'purge-me-'.uniqid(), 'type' => 'restaurant']);
    }

    public function test_purge_all_refuses_in_production_without_the_switch(): void
    {
        $this->business();
        $this->app['env'] = 'production';
        config(['app.allow_purge_all' => false]);

        $code = Artisan::call('business:purge-all', ['--force' => true]);

        $this->assertSame(1, $code);
        $this->assertSame(1, Business::withTrashed()->count());
        $this->assertStringContainsString('disabled in production', Artisan::output());
    }

    public function test_purge_all_in_production_also_needs_the_typed_confirmation(): void
    {
        $this->business();
        $this->app['env'] = 'production';
        config(['app.allow_purge_all' => true]);

        $this->assertSame(1, Artisan::call('business:purge-all', ['--force' => true]));
        $this->assertSame(1, Artisan::call('business:purge-all', ['confirmation' => 'yes', '--force' => true]));
        $this->assertSame(1, Business::withTrashed()->count());

        $this->assertSame(0, Artisan::call('business:purge-all', ['confirmation' => 'PURGE-ALL-BUSINESSES', '--force' => true]));
        $this->assertSame(0, Business::withTrashed()->count());
    }

    public function test_purge_all_outside_production_is_unchanged(): void
    {
        $this->business();
        $this->assertSame(0, Artisan::call('business:purge-all', ['--force' => true]));
        $this->assertSame(0, Business::withTrashed()->count());
    }

    public function test_purge_refuses_a_wallet_with_a_balance_unless_forced(): void
    {
        $business = $this->business();
        BusinessWallet::create(['business_id' => $business->id, 'currency' => 'PKR', 'balance_minor' => 500000, 'reserved_minor' => 0]);
        Log::spy();

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), "reason" => "test purge reason"])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BUSINESS_PURGE_WALLET_NOT_EMPTY');
        $this->assertNotNull(Business::withTrashed()->find($business->id));

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'force' => true, 'reason' => 'test purge reason'])->assertOk();
        $this->assertNull(Business::withTrashed()->find($business->id));
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $ctx = []) => $m === 'Business purged by SuperAdmin' && ($ctx['forced'] ?? null) === true && $ctx['wallet_balance_minor'] === 500000)->once();
    }

    public function test_purge_of_a_business_without_funds_works_without_force(): void
    {
        $business = $this->business();
        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), "reason" => "test purge reason"])->assertOk();
        $this->assertNull(Business::withTrashed()->find($business->id));
    }

    public function test_purge_failure_does_not_leak_exception_details(): void
    {
        $business = $this->business();
        // Force a failure inside the transaction.
        \App\Models\Business::deleting(fn () => throw new \RuntimeException('secret-internal-detail /var/www/app/Thing.php'));

        $res = $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), "reason" => "test purge reason"]);

        $res->assertStatus(500);
        $body = $res->getContent();
        $this->assertStringNotContainsString('secret-internal-detail', $body);
        $this->assertStringNotContainsString('error_class', $body);
        $this->assertStringNotContainsString('RuntimeException', $body);
        $this->assertStringNotContainsString('.php', $body);
        $this->assertNotNull(Business::withTrashed()->find($business->id), 'the transaction rolled back');
    }

    public function test_files_are_deleted_only_after_the_database_commit(): void
    {
        $business = $this->business();
        $dir = storage_path("app/baileys_sessions/{$business->id}");
        @mkdir($dir, 0755, true);
        file_put_contents("{$dir}/creds.json", '{}');
        \App\Models\Business::deleting(fn () => throw new \RuntimeException('boom'));

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), "reason" => "test purge reason"])->assertStatus(500);

        $this->assertFileExists("{$dir}/creds.json", 'a rolled-back purge keeps the files');
        @unlink("{$dir}/creds.json");
        @rmdir($dir);
    }
}
