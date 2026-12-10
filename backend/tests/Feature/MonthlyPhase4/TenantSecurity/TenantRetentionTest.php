<?php

namespace Tests\Feature\MonthlyPhase4\TenantSecurity;

use App\Domain\Business\TenantRetentionService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\MonthlyPhase3\Payments\PaymentFixtures;
use Tests\Support\SuperAdminStepUp;
use Tests\TestCase;

/** P4d: tenant retention and deletion against the immutable monthly financial records (docs/billing/TENANT_LIFECYCLE_RETENTION.md). */
class TenantRetentionTest extends TestCase
{
    use SuperAdminStepUp;
    use PaymentFixtures;
    use RefreshDatabase;

    private const REASON = 'closure requested by the owner, ticket 4711';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
    }

    private ?User $adminUser = null;

    /** One SuperAdmin with 2FA per test: destructive actions need a fresh authenticator code. */
    protected function admin(): User
    {
        return $this->adminUser ??= $this->withTwoFactor(User::factory()->create(['is_superadmin' => true]));
    }

    private function code(): string
    {
        return $this->freshCode($this->admin());
    }

    /** @return array<string, int> row count of every retained table for the business */
    private function ledger(Business $business): array
    {
        $counts = [];
        foreach (TenantRetentionService::RETAINED_TABLES as $table) {
            $counts[$table] = DB::table($table)->where('business_id', $business->id)->count();
        }

        return $counts;
    }

    /** @return array{0: Business, 1: User} a monthly tenant with a pending payment (so periods/payments exist too) and operational data */
    private function tenantWithLedger(): array
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $this->pending($owner, $business, $invoice);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Real Customer', 'phone' => '+923001112233', 'delivery_address' => '12 Real Street']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'status' => 'active', 'handling_mode' => 'ai']);
        Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'message_type' => 'text', 'content' => 'secret words', 'status' => 'delivered']);

        return [$business, $owner];
    }

    public function test_purge_refuses_a_business_with_retained_financial_records_and_deletes_nothing(): void
    {
        [$business, $owner] = $this->tenantWithLedger();
        $before = $this->ledger($business);

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON, 'force' => true])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BUSINESS_PURGE_RETAINED_FINANCIAL_RECORDS')
            ->assertJsonPath('error.details.retained_records.subscription_invoices', 1);

        $this->assertNotNull(Business::withTrashed()->find($business->id));
        $this->assertNotNull(User::find($owner->id), 'no half delete: the owner account is intact');
        $this->assertSame($before, $this->ledger($business));
        $this->assertSame(1, DB::table('messages')->where('business_id', $business->id)->count());
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'purge_refused')->count());
    }

    public function test_purge_needs_a_reason_and_supports_dry_run(): void
    {
        $business = $this->makeBusiness();
        $admin = $this->admin();

        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge")->assertStatus(422);
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => 'short'])->assertStatus(422);

        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['reason' => self::REASON, 'dry_run' => true])
            ->assertOk()->assertJsonPath('data.dry_run', true);
        $this->assertNotNull(Business::withTrashed()->find($business->id), 'a dry run deletes nothing');

        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON])->assertOk();
        $this->assertNull(Business::withTrashed()->find($business->id));
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'purge')->where('outcome', 'completed')->count(), 'the audit row outlives the business');
    }

    public function test_purge_all_refuses_listing_the_retained_business_and_changes_nothing(): void
    {
        [$business, $owner] = $this->tenantWithLedger();
        $plain = $this->makeBusiness();
        $before = $this->ledger($business);

        $code = Artisan::call('business:purge-all', ['--force' => true]);

        $this->assertSame(1, $code);
        $out = Artisan::output();
        $this->assertStringContainsString("retained financial records", $out);
        $this->assertStringContainsString((string) $business->id, $out);
        $this->assertNotNull(Business::withTrashed()->find($business->id));
        $this->assertNotNull(Business::withTrashed()->find($plain->id), 'all-or-nothing: the clean tenant is not purged either');
        $this->assertNotNull(User::find($owner->id));
        $this->assertSame(1, DB::table('business_members')->where('business_id', $business->id)->count());
        $this->assertSame($before, $this->ledger($business));
    }

    public function test_purge_all_dry_run_lists_and_changes_nothing(): void
    {
        $plain = $this->makeBusiness();

        $this->assertSame(0, Artisan::call('business:purge-all', ['--dry-run' => true]));
        $this->assertStringContainsString('Dry run: 1 business(es) would be purged', Artisan::output());
        $this->assertNotNull(Business::withTrashed()->find($plain->id));

        [$retained] = $this->tenantWithLedger();
        $this->assertSame(1, Artisan::call('business:purge-all', ['--dry-run' => true]), 'a dry run reports the refusal with a non-zero exit');
        $this->assertNotNull(Business::withTrashed()->find($retained->id));
    }

    public function test_purge_all_with_skip_retained_purges_only_the_clean_tenants(): void
    {
        [$business, $owner] = $this->tenantWithLedger();
        $plain = $this->makeBusiness();
        $before = $this->ledger($business);

        $this->assertSame(0, Artisan::call('business:purge-all', ['--force' => true, '--skip-retained' => true]));

        $this->assertNull(Business::withTrashed()->find($plain->id));
        $this->assertNotNull(Business::withTrashed()->find($business->id));
        $this->assertNotNull(User::find($owner->id));
        $this->assertSame($before, $this->ledger($business));
    }

    public function test_anonymise_dry_run_changes_nothing(): void
    {
        [$business] = $this->tenantWithLedger();

        $this->actingAs($this->admin())->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['reason' => self::REASON, 'dry_run' => true])
            ->assertOk()->assertJsonPath('data.dry_run', true)->assertJsonPath('data.retained.subscription_invoices', 1)->assertJsonPath('data.removed.messages', 1);

        $fresh = Business::withTrashed()->find($business->id);
        $this->assertSame($business->name, $fresh->name);
        $this->assertNull($fresh->deleted_at);
        $this->assertSame(1, DB::table('messages')->where('business_id', $business->id)->count());
    }

    public function test_anonymise_scrubs_personal_data_and_keeps_the_ledger_untouched(): void
    {
        [$business, $owner] = $this->tenantWithLedger();
        $owner->createToken('t');
        $ledgerBefore = $this->ledger($business);
        $invoiceBefore = (array) DB::table('subscription_invoices')->where('business_id', $business->id)->first();
        $paymentBefore = (array) DB::table('subscription_payments')->where('business_id', $business->id)->first();
        $customerCount = Customer::withoutGlobalScopes()->where('business_id', $business->id)->count();

        $this->actingAs($this->admin())->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => 'wrong'])
            ->assertStatus(422)->assertJsonPath('error.code', 'CONFIRMATION_MISMATCH');
        $this->assertNull(Business::withTrashed()->find($business->id)->deleted_at);

        $this->actingAs($this->admin())->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => $business->name])
            ->assertOk()->assertJsonPath('data.already_anonymised', false);

        $fresh = Business::withTrashed()->find($business->id);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertSame('archived', $fresh->approval_status);
        $this->assertNotSame($business->name, $fresh->name);
        $this->assertNull($fresh->phone);
        $this->assertNotEmpty($fresh->metadata['anonymised_at']);

        // personal and operational data is gone or scrubbed
        $this->assertSame(0, DB::table('messages')->where('business_id', $business->id)->count());
        $this->assertSame(0, DB::table('conversations')->where('business_id', $business->id)->count());
        $this->assertSame($customerCount, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $customer = Customer::withoutGlobalScopes()->where('business_id', $business->id)->first();
        $this->assertSame('Anonymised customer', $customer->name);
        $this->assertStringStartsWith('anon-', $customer->phone);
        $this->assertNull($customer->delivery_address);
        $ownerRow = User::find($owner->id);
        $this->assertSame('Removed user', $ownerRow->name);
        $this->assertStringEndsWith('@anonymised.invalid', $ownerRow->email);
        $this->assertSame(0, $ownerRow->tokens()->count());
        $this->assertSame(0, DB::table('business_members')->where('business_id', $business->id)->where('is_active', true)->count());

        // the financial ledger is byte-for-byte the same
        $this->assertSame($ledgerBefore, $this->ledger($business));
        $this->assertSame($invoiceBefore, (array) DB::table('subscription_invoices')->where('business_id', $business->id)->first());
        $this->assertSame($paymentBefore, (array) DB::table('subscription_payments')->where('business_id', $business->id)->first());

        // audit
        $event = DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'anonymise')->first();
        $this->assertSame('completed', $event->outcome);
        $this->assertSame(self::REASON, $event->reason);
        $this->assertSame(hash('sha256', $business->name), $event->business_name_hash);
        $this->assertStringNotContainsString($business->name, (string) json_encode($event));
    }

    public function test_anonymise_is_idempotent_and_a_later_purge_is_still_refused(): void
    {
        [$business] = $this->tenantWithLedger();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => $business->name])->assertOk();

        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => 'whatever'])
            ->assertOk()->assertJsonPath('data.already_anonymised', true);
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON])->assertStatus(409);
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'anonymise')->count());
    }

    public function test_anonymise_keeps_a_user_who_also_belongs_to_another_business(): void
    {
        [$business, $owner] = $this->tenantWithLedger();
        $other = $this->makeBusiness();
        $this->member($other, 'owner'); // unrelated
        \App\Models\BusinessMember::create(['business_id' => $other->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($this->admin())->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => $business->name])->assertOk();

        $this->assertSame($owner->email, User::find($owner->id)->email, 'a shared account is not scrubbed');
        $this->assertSame(1, DB::table('business_members')->where('business_id', $other->id)->where('user_id', $owner->id)->where('is_active', true)->count());
    }

    public function test_anonymise_and_purge_are_superadmin_only_and_need_2fa_when_required(): void
    {
        [$business, $owner] = $this->tenantWithLedger();
        $body = ['reason' => self::REASON, 'confirm_name' => $business->name];

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", $body)->assertStatus(401);
        $this->actingAs($owner)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", $body)->assertStatus(403);
        $this->actingAs($owner)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON])->assertStatus(403);

        config(['security.superadmin.two_factor_required' => true]);
        $noTwoFactor = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($noTwoFactor)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", $body)->assertStatus(403)->assertJsonPath('error.code', 'TWO_FACTOR_SETUP_REQUIRED');
        $this->actingAs($noTwoFactor)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['reason' => self::REASON])->assertStatus(403)->assertJsonPath('error.code', 'TWO_FACTOR_SETUP_REQUIRED');
        $this->assertNull(Business::withTrashed()->find($business->id)->deleted_at);
    }

    public function test_destructive_actions_need_a_fresh_single_use_authenticator_code_and_change_nothing_without_it(): void
    {
        [$business] = $this->tenantWithLedger();
        $before = $this->ledger($business);
        $path = "/api/v1/superadmin/businesses/{$business->id}/anonymise";
        $body = ['reason' => self::REASON, 'confirm_name' => $business->name];
        $admin = $this->admin();

        $this->actingAs($admin)->postJson($path, $body)->assertStatus(403)->assertJsonPath('error.code', 'STEP_UP_REQUIRED');
        $this->actingAs($admin)->postJson($path, $body + ['totp_code' => '000000'])->assertStatus(403)->assertJsonPath('error.code', 'STEP_UP_INVALID');
        $this->assertEmpty(Business::withTrashed()->find($business->id)->metadata['anonymised_at'] ?? null, 'nothing happened without a valid code');
        $this->assertSame(2, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'anonymise_step_up_refused')->count());

        $code = $this->code();
        $this->actingAs($admin)->postJson($path, $body + ['totp_code' => $code])->assertOk();
        $this->assertSame($before, $this->ledger($business), 'the ledger is untouched');

        // The same code cannot be replayed for the next destructive action.
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['reason' => self::REASON])->assertStatus(409);
        $plain = $this->makeBusiness();
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$plain->id}/purge", ['reason' => self::REASON, 'totp_code' => $code])
            ->assertStatus(403)->assertJsonPath('error.code', 'STEP_UP_INVALID');
        $this->assertNotNull(Business::withTrashed()->find($plain->id));
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$plain->id}/purge", ['reason' => self::REASON, 'dry_run' => true])->assertOk();
    }

    public function test_a_payg_tenant_with_ledger_records_is_protected_exactly_like_a_monthly_one(): void
    {
        $payg = $this->makeBusiness();
        $columns = \Illuminate\Support\Facades\Schema::getColumnListing('wallet_transactions');
        $row = ['id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $payg->id, 'wallet_id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'topup', 'source_type' => 'topup', 'source_id' => 'x',
            'amount_minor' => 500000, 'balance_delta_minor' => 500000, 'reserved_delta_minor' => 0, 'balance_after_minor' => 500000, 'reserved_after_minor' => 0, 'currency' => 'PKR', 'revision' => 0, 'idempotency_key' => 'ret-'.uniqid(),
            'created_at' => now(), 'updated_at' => now()];
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        DB::table('wallet_transactions')->insert(array_intersect_key($row, array_flip($columns)) + array_fill_keys(array_diff($columns, array_keys($row), ['id']), null));
        $service = app(TenantRetentionService::class);
        $this->assertSame(['wallet_transactions' => 1], $service->retainedRecords($payg->id));

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$payg->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON, 'force' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_PURGE_RETAINED_FINANCIAL_RECORDS')->assertJsonPath('error.details.retained_records.wallet_transactions', 1);
        $this->assertNotNull(Business::withTrashed()->find($payg->id));
        $this->assertSame(1, DB::table('wallet_transactions')->where('business_id', $payg->id)->count());

        $this->actingAs($this->admin())->postJson("/api/v1/superadmin/businesses/{$payg->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => $payg->name])->assertOk();
        $this->assertSame(1, DB::table('wallet_transactions')->where('business_id', $payg->id)->count(), 'anonymising keeps the PAYG ledger');
    }

    public function test_repeated_wrong_codes_lock_the_step_up(): void
    {
        $business = $this->makeBusiness();
        $admin = $this->admin();
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('STEP_UP_INVALID', app(\App\Services\SuperAdminTwoFactorService::class)->stepUp($admin, '111111'));
        }
        // Even the right code is refused while locked (the route's own throttle is a second, separate limit).
        $this->assertSame('STEP_UP_LOCKED', app(\App\Services\SuperAdminTwoFactorService::class)->stepUp($admin, $this->code()));
        $this->assertNotNull(Business::withTrashed()->find($business->id));
    }

    public function test_purging_a_payg_business_keeps_its_immutable_model_history_and_accounts_for_the_orphans(): void
    {
        $payg = $this->makeBusiness();
        $this->addHistory($payg, 1, 'payg', now()->subDays(3));
        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$payg->id}/purge", ['reason' => self::REASON, 'totp_code' => $this->code()])->assertOk();

        $this->assertSame(1, DB::table('business_commercial_models')->where('business_id', $payg->id)->count(), 'append-only history is never deleted');
        $event = DB::table('tenant_lifecycle_events')->where('business_id', $payg->id)->where('action', 'purge')->first();
        $this->assertSame(1, json_decode($event->details ?? $event->metadata ?? '{}', true)['orphaned_model_history_rows'] ?? null, 'the orphaned rows are recorded in the append-only trail');
    }

    public function test_lifecycle_events_are_append_only(): void
    {
        $business = $this->makeBusiness();
        app(TenantRetentionService::class)->event($business->id, $business->name, 'dry_run_purge', 'dry_run', null, 'x', []);

        $this->expectExceptionMessage('TENANT_LIFECYCLE_EVENT_IMMUTABLE');
        DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->delete();
    }

    public function test_lifecycle_events_cannot_be_updated(): void
    {
        $business = $this->makeBusiness();
        app(TenantRetentionService::class)->event($business->id, $business->name, 'dry_run_purge', 'dry_run', null, 'x', []);

        $this->expectExceptionMessage('TENANT_LIFECYCLE_EVENT_IMMUTABLE');
        DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->update(['reason' => 'edited']);
    }

    /** Fail closed: a table that references businesses AND refuses deletes must be listed as retained (or consciously exempted). */
    public function test_every_delete_guarded_business_table_is_registered_as_retained(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger introspection; PostgreSQL is covered by PostgresMonthlyTenantLifecycleTest.');
        }
        $guarded = collect(DB::select("select distinct tbl_name from sqlite_master where type='trigger' and sql like '%DELETE%'"))->pluck('tbl_name')->all();
        // Catalogue tables (no business_id) and the audit trail of this very feature are not tenant ledgers; model history is handled by the
        // 'monthly' rule in retainedRecords() because PAYG restaurants have history rows too.
        $exempt = ['subscription_plan_versions', 'subscription_plans', 'tenant_lifecycle_events', 'business_commercial_models'];
        foreach ($guarded as $table) {
            if (in_array($table, $exempt, true) || ! Schema::hasColumn($table, 'business_id')) {
                continue;
            }
            $this->assertContains($table, TenantRetentionService::RETAINED_TABLES, "{$table} refuses deletes but is not registered in TenantRetentionService::RETAINED_TABLES");
        }
        foreach (TenantRetentionService::RETAINED_TABLES as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'business_id'), "{$table} must exist with a business_id column");
        }
    }

    public function test_monthly_model_history_alone_makes_a_business_retained_but_payg_history_does_not(): void
    {
        $payg = $this->makeBusiness();
        $this->addHistory($payg, 1, 'payg', now()->subDays(3));
        $monthly = $this->makeBusiness();
        $this->addHistory($monthly, 1, 'monthly_subscription', now()->subDays(3));
        $service = app(TenantRetentionService::class);

        $this->assertSame([], $service->retainedRecords($payg->id));
        $this->assertSame(['business_commercial_models(monthly_subscription)' => 1], $service->retainedRecords($monthly->id));
    }

    public function test_hard_deleting_a_retained_table_row_is_still_refused_by_the_database(): void
    {
        [$business] = $this->tenantWithLedger();

        $this->expectExceptionMessage('SUBSCRIPTION_INVOICE_IMMUTABLE');
        DB::table('subscription_invoices')->where('business_id', $business->id)->delete();
    }

    public function test_an_order_survives_anonymisation_without_personal_data(): void
    {
        [$business] = $this->tenantWithLedger();
        $customer = Customer::withoutGlobalScopes()->where('business_id', $business->id)->first();
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'X-1', 'status' => 'delivered', 'fulfillment_type' => 'delivery',
            'subtotal' => 500, 'delivery_fee' => 0, 'discount' => 0, 'total' => 500, 'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'dashboard',
            'placed_at' => now(), 'delivery_address' => '12 Real Street', 'notes' => 'ring twice',
        ]);

        $this->actingAs($this->admin())->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => $business->name])->assertOk();

        $row = DB::table('restaurant_orders')->where('id', $order->id)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->delivery_address);
        $this->assertNull($row->notes);
        $this->assertEquals(500, $row->total);
    }
}
