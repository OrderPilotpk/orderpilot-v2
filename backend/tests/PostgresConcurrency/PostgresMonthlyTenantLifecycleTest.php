<?php

namespace Tests\PostgresConcurrency;

use App\Domain\Business\TenantRetentionService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SuperAdminStepUp;
use Tests\TestCase;

/**
 * Tenant retention and deletion (P4d) on REAL PostgreSQL (disposable container only): the immutability triggers stop a cascading business
 * delete as a whole (nothing half-deleted), the purge endpoint refuses before touching anything, anonymisation keeps the ledger byte for
 * byte, and the lifecycle audit table is append-only. The shared database is not refreshed; each test builds its own uniquely named rows.
 */
class PostgresMonthlyTenantLifecycleTest extends TestCase
{
    use SuperAdminStepUp;
    private const REASON = 'closure requested by the owner, ticket 4711';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
    }

    /** @return array{0: Business, 1: User, 2: SubscriptionInvoice} */
    private function tenant(): array
    {
        $business = Business::create([
            'name' => 'PG Life '.uniqid(), 'slug' => 'pg-life-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $plan = SubscriptionPlan::query()->create(['slug' => 'pgl-'.Str::lower(Str::random(10)), 'internal_name' => 'PGL', 'status' => 'published', 'visibility' => 'public']);
        $version = SubscriptionPlanVersion::query()->create(['plan_id' => $plan->id, 'version' => 1, 'name' => 'PGL', 'price_minor' => 250000, 'currency' => 'PKR', 'interval' => 'month', 'features' => [], 'limits' => [], 'status' => 'published', 'published_at' => now()]);
        $sub = BusinessSubscription::query()->create(['business_id' => $business->id, 'plan_id' => $plan->id, 'plan_version_id' => $version->id, 'started_at' => now()->subDays(20), 'anchor_day' => 1, 'timezone' => 'UTC', 'current_guard' => 'current']);
        $invoice = SubscriptionInvoice::query()->create([
            'invoice_number' => 'PGL-'.Str::upper(Str::random(12)), 'business_id' => $business->id, 'subscription_id' => $sub->id, 'plan_version_id' => $version->id,
            'plan_snapshot' => ['name' => 'PGL', 'version' => 1, 'price_minor' => 250000], 'amount_minor' => 250000, 'currency' => 'PKR', 'kind' => 'initial',
            'expected_period_start' => now()->addDays(2), 'issued_at' => now()->subDay(), 'due_at' => now()->addDays(5), 'status' => 'open', 'terms_changed' => false, 'issue_key' => 'k-'.Str::uuid(),
        ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Real Customer', 'phone' => '+9230099'.random_int(10000, 99999), 'delivery_address' => '12 Real Street']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'status' => 'active', 'handling_mode' => 'ai']);
        Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'message_type' => 'text', 'content' => 'secret words', 'status' => 'delivered']);

        return [$business, $owner, $invoice];
    }

    private ?User $adminUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= $this->withTwoFactor(User::factory()->create(['is_superadmin' => true]));
    }

    private function code(): string
    {
        return $this->freshCode($this->admin());
    }

    /** @return array<string, int> */
    private function ledger(Business $business): array
    {
        $counts = [];
        foreach (TenantRetentionService::RETAINED_TABLES as $table) {
            $counts[$table] = DB::table($table)->where('business_id', $business->id)->count();
        }

        return $counts;
    }

    public function test_a_cascading_business_delete_is_stopped_by_the_triggers_as_a_whole(): void
    {
        [$business, $owner] = $this->tenant();
        $before = $this->ledger($business);

        try {
            DB::transaction(fn () => $business->forceDelete());
            $this->fail('the cascade must be refused by the immutability trigger');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_INVOICE_IMMUTABLE', $e->getMessage());
        }

        $this->assertNotNull(Business::withTrashed()->find($business->id));
        $this->assertSame($before, $this->ledger($business));
        $this->assertNotNull(User::find($owner->id));
        $this->assertSame(1, DB::table('messages')->where('business_id', $business->id)->count(), 'nothing half-deleted');
    }

    public function test_purge_is_refused_before_anything_is_touched_and_is_audited(): void
    {
        [$business, $owner] = $this->tenant();
        $before = $this->ledger($business);

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON, 'force' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_PURGE_RETAINED_FINANCIAL_RECORDS');

        $this->assertNotNull(Business::withTrashed()->find($business->id));
        $this->assertNotNull(User::find($owner->id));
        $this->assertSame($before, $this->ledger($business));
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'purge_refused')->count());
    }

    public function test_anonymise_keeps_the_ledger_and_scrubs_personal_data(): void
    {
        [$business, $owner, $invoice] = $this->tenant();
        $before = $this->ledger($business);
        $invoiceRow = (array) DB::table('subscription_invoices')->where('id', $invoice->id)->first();
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['reason' => self::REASON, 'dry_run' => true])
            ->assertOk()->assertJsonPath('data.dry_run', true);
        $this->assertSame(1, DB::table('messages')->where('business_id', $business->id)->count());

        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => $business->name])->assertOk();

        $fresh = Business::withTrashed()->find($business->id);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertNotSame($business->name, $fresh->name);
        $this->assertNotEmpty($fresh->metadata['anonymised_at']);
        $this->assertSame(0, DB::table('messages')->where('business_id', $business->id)->count());
        $this->assertStringStartsWith('anon-', (string) DB::table('customers')->where('business_id', $business->id)->value('phone'));
        $this->assertSame('Removed user', User::find($owner->id)->name);
        $this->assertSame($before, $this->ledger($business));
        $this->assertSame($invoiceRow, (array) DB::table('subscription_invoices')->where('id', $invoice->id)->first());
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'anonymise')->where('outcome', 'completed')->count());

        // idempotent, and a later purge stays refused
        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/anonymise", ['totp_code' => $this->code(), 'reason' => self::REASON, 'confirm_name' => 'x'])
            ->assertOk()->assertJsonPath('data.already_anonymised', true);
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON])->assertStatus(409);
    }

    public function test_a_tenant_without_financial_records_is_still_purgeable(): void
    {
        $business = Business::create(['name' => 'PG Plain '.uniqid(), 'slug' => 'pg-plain-'.uniqid(), 'type' => 'restaurant', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);

        $this->actingAs($this->admin())->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->code(), 'reason' => self::REASON])->assertOk();

        $this->assertNull(Business::withTrashed()->find($business->id));
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $business->id)->where('action', 'purge')->where('outcome', 'completed')->count(), 'the audit row outlives the business');
    }

    public function test_lifecycle_events_are_append_only_in_postgresql(): void
    {
        $id = (string) Str::uuid();
        app(TenantRetentionService::class)->event($id, 'PG name', 'dry_run_purge', 'dry_run', null, 'x', []);

        foreach ([fn () => DB::table('tenant_lifecycle_events')->where('business_id', $id)->update(['reason' => 'edited']), fn () => DB::table('tenant_lifecycle_events')->where('business_id', $id)->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('the audit table must refuse update and delete');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('TENANT_LIFECYCLE_EVENT_IMMUTABLE', $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('tenant_lifecycle_events')->where('business_id', $id)->count());
    }

    public function test_every_delete_guarded_business_table_is_registered_as_retained_on_postgresql(): void
    {
        $guarded = collect(DB::select(<<<'SQL'
            SELECT DISTINCT c.relname AS tbl
            FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
            WHERE NOT t.tgisinternal AND (t.tgtype & 8) = 8
            SQL))->pluck('tbl')->all();   // tgtype bit 8 = DELETE
        $exempt = ['subscription_plan_versions', 'subscription_plans', 'tenant_lifecycle_events', 'business_commercial_models'];
        $this->assertNotEmpty($guarded);
        foreach ($guarded as $table) {
            $hasBusiness = (bool) DB::selectOne("select 1 as x from information_schema.columns where table_name = ? and column_name = 'business_id'", [$table]);
            if (in_array($table, $exempt, true) || ! $hasBusiness) {
                continue;
            }
            $this->assertContains($table, TenantRetentionService::RETAINED_TABLES, "{$table} refuses deletes but is not registered as retained");
        }
    }
}
