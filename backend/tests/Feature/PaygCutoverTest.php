<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialReadService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\ReferenceClaimLock;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialBillingPlatformSetting;
use App\Models\CommercialPayment;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/**
 * One commercial billing path for new activity: a prepaid restaurant pays from its wallet and never gets a weekly
 * statement, a statement payment or a postpaid debt. A weekly-billed restaurant keeps its old billing untouched
 * until a SuperAdmin moves it, and only when it owes nothing and nothing is waiting.
 */
class PaygCutoverTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private BillingModeService $modes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWalletReceivingAccounts();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->modes = app(BillingModeService::class);
        Storage::fake('local');
        config(['commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- who is prepaid -----------------------------------------------------------------------------------------

    public function test_a_newly_approved_restaurant_is_prepaid_and_an_existing_account_is_never_converted_by_approval(): void
    {
        $this->seed(PlanSeeder::class);
        $admin = User::factory()->create(['is_superadmin' => true]);
        CommercialBillingPlatformSetting::updateOrCreate(['id' => CommercialBillingPlatformSetting::SINGLETON_ID], [
            'default_rate_basis_points' => 300, 'default_billable_sources' => ['whatsapp_ai', 'table_qr', 'web'],
            'default_eligible_components' => ['items', 'delivery'], 'default_discount_treatment' => 'after_discount',
            'pdf_generation_enabled' => false, 'reminders_enabled' => true,
        ]);

        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner New', 'email' => 'newowner@example.com', 'password' => 'Password123!', 'business_name' => 'Brand New Kitchen',
            'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad', 'phone' => '+923001199999',
        ])->assertStatus(201);
        $new = Business::where('name', 'Brand New Kitchen')->firstOrFail();
        $this->assertSame('legacy_weekly', $this->modes->modeFor($new->id));

        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$new->id}/approve", ['plan_id' => 'business', 'trial_days' => 14])->assertOk();

        $mode = BusinessBillingMode::query()->where('business_id', $new->id)->sole();
        $this->assertSame('prepaid_payg', $mode->mode);
        $this->assertSame('new_restaurant', $mode->source);
        $this->assertTrue($this->modes->isPrepaid($new->id));

        // An account that already has billing history is not converted when it is (re)approved.
        $existing = $this->legacyBusiness();
        $this->pricing($existing);
        app(CommercialPricingProvisioner::class)->applyPlatformTemplate($existing, now(), now()->addDays(14));
        $this->assertFalse($this->modes->isPrepaid($existing->id));
        $this->assertSame(0, BusinessBillingMode::query()->where('business_id', $existing->id)->count());
    }

    public function test_the_billing_mode_row_is_permanent_and_assigning_it_twice_creates_one(): void
    {
        $business = $this->legacyBusiness();
        $first = $this->modes->assignToNewBusiness($business);
        $this->assertNotNull($first);
        $this->assertNull($this->modes->assignToNewBusiness($business));
        $this->assertSame(1, BusinessBillingMode::query()->where('business_id', $business->id)->count());

        $this->assertThrowsAccounting('COMMERCIAL_BILLING_MODE_IMMUTABLE', fn () => BusinessBillingMode::query()->find($first->id)->update(['mode' => 'legacy_weekly']));
        $this->assertThrowsAccounting('COMMERCIAL_BILLING_MODE_IMMUTABLE', fn () => BusinessBillingMode::query()->find($first->id)->delete());
    }

    // ---- weekly billing is closed to a prepaid restaurant ---------------------------------------------------------

    public function test_a_prepaid_restaurants_orders_cannot_enter_weekly_billing(): void
    {
        $business = $this->legacyBusiness();
        $this->modes->assignToNewBusiness($business);
        $this->pricing($business);
        // A prepaid restaurant's web order is free under PAYG: its fee record is excluded, never charged to anyone.
        $entry = $this->chargedOrder($business, now());
        $this->assertSame([OrderBillingEntry::STATUS_EXCLUDED, 'prepaid_source_free', 0], [$entry->billing_status, $entry->exclusion_reason, $entry->fee_amount_minor]);

        $statements = app(CommercialStatementService::class);
        $start = now()->startOfDay();
        $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENTS', fn () => $statements->generateDraft($business->id, $start, $start->copy()->addDay()));

        // Even an open statement that somehow exists cannot be finalized, and it never picks up the fee.
        $open = BusinessBillingStatement::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'statement_number' => 'STRAY-'.uniqid(), 'period_start' => $start, 'period_end' => $start->copy()->addDay(),
            'currency' => 'PKR', 'statement_status' => BusinessBillingStatement::STATUS_OPEN, 'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID,
        ]);
        $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENTS', fn () => $statements->finalize($open, null, 'try', 'system'));
        $this->assertSame(0, DB::table('business_billing_statement_items')->where('order_billing_entry_id', $entry->id)->count());
    }

    public function test_the_weekly_schedule_bills_only_weekly_restaurants(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $weekly = $this->legacyBusiness('Asia/Karachi');
        $prepaid = $this->legacyBusiness('Asia/Karachi');
        $this->modes->assignToNewBusiness($prepaid);
        foreach ([$weekly, $prepaid] as $business) {
            $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
            $this->chargedOrder($business, Carbon::parse('2026-09-30 10:00:00 UTC'));
        }

        $this->assertSame(0, Artisan::call('commercial:generate-statements'));

        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $weekly->id)->where('statement_status', 'finalized')->count());
        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $prepaid->id)->count());
        // The prepaid restaurant is not even visited, so the run reports no failure for it.
        $this->assertStringContainsString('failed=0', Artisan::output());
    }

    public function test_a_prepaid_restaurant_cannot_submit_or_verify_a_statement_payment(): void
    {
        $owner = User::factory()->create();
        $business = $this->legacyBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->modes->assignToNewBusiness($business);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/billing/payments', ['amount_minor' => 500, 'currency' => 'PKR', 'payment_method' => 'raast', 'external_reference' => 'NOPE-1'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS'));
        $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS', fn () => app(CommercialPaymentService::class)->submit($business->id, ['amount_minor' => 500, 'currency' => 'PKR', 'payment_method' => 'cash'], (string) $owner->id));

        // A claim that was somehow already pending cannot be verified into a statement either.
        $stray = CommercialPayment::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => 500, 'currency' => 'PKR', 'payment_method' => 'cash', 'status' => CommercialPayment::STATUS_PENDING,
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ]);
        $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS', fn () => app(CommercialPaymentService::class)->verify($stray->id, [['statement_id' => (string) Str::uuid(), 'amount_minor' => 500]], 'admin'));
        $this->assertSame(CommercialPayment::STATUS_PENDING, $stray->fresh()->status);
    }

    public function test_running_out_of_wallet_funds_never_creates_a_postpaid_debt(): void
    {
        $business = $this->legacyBusiness();
        $this->modes->assignToNewBusiness($business);
        $this->pricing($business, null, ['web', 'whatsapp_ai']);
        $lifecycle = app(WalletOrderLifecycle::class);

        // No funds: a new billable (WhatsApp AI) order cannot hold any, and nothing weekly appears.
        $order = $this->openOrder($business, 1_000, 'whatsapp_ai');
        $this->assertThrowsAny(WalletInsufficientFundsException::class, fn () => $lifecycle->reserveForOrder($order));

        // An order completed without a hold is not quietly free and not a postpaid debt either: its fee record waits for review,
        // the SuperAdmin is told, and nothing weekly appears.
        $order->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);
        $this->assertSame([OrderBillingEntry::STATUS_PENDING, 'wallet_hold_missing'], [$entry->billing_status, $entry->exclusion_reason]);
        $this->assertTrue(DB::table('business_incidents')->where('business_id', $business->id)->where('kind', 'wallet_settlement')->exists());
        $start = now()->startOfDay();
        $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENTS', fn () => app(CommercialStatementService::class)->generateDraft($business->id, $start, $start->copy()->addDay()));

        foreach (['business_billing_statements', 'business_billing_statement_items', 'commercial_payments', 'billing_adjustments', 'commercial_billing_collections'] as $table) {
            $this->assertSame(0, DB::table($table)->where('business_id', $business->id)->count(), $table);
        }
        $this->assertTrue($this->modes->readiness($business->id)['mode'] === 'prepaid_payg');
    }

    // ---- the wallet is closed to a weekly restaurant --------------------------------------------------------------

    public function test_a_weekly_restaurant_cannot_top_up_hold_wallet_funds_or_have_a_top_up_verified(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->legacyBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->post('/api/v1/billing/wallet/topups', [
            'amount_minor' => 50_000, 'payment_method' => 'jazzcash', 'reference' => 'LEGACY-TOPUP-1', 'idempotency_key' => 'k-1',
            'file' => UploadedFile::fake()->createWithContent('p.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==')),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'WALLET_TOPUP_NOT_PREPAID'));
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());

        // A claim that exists for a weekly restaurant cannot be verified into a wallet it cannot use.
        $claim = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => 50_000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'OLD-CLAIM-1',
            'reference_key' => 'bank_transfer:OLDCLAIM1', 'status' => WalletTopUp::STATUS_PENDING, 'idempotency_key' => 'old', 'minimum_applied_minor' => 50_000,
            'proof_disk' => 'local', 'proof_path' => 'p.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1, 'proof_sha256' => hash('sha256', 'a'),
            'proof_key' => hash('sha256', 'a'), 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ]);
        $this->assertThrowsAccounting('WALLET_TOPUP_NOT_PREPAID', fn () => app(WalletTopUpService::class)->verify($claim->id, (string) $admin->id));

        $order = $this->openOrder($business, 1_000);
        $this->assertThrowsAccounting('WALLET_NOT_PREPAID', fn () => app(WalletOrderLifecycle::class)->reserveForOrder($order));
    }

    // ---- moving an existing restaurant: nothing is written off ----------------------------------------------------

    public function test_a_weekly_restaurant_cannot_move_while_anything_is_owed_waiting_or_open(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $start = now()->startOfDay();
        $statements = app(CommercialStatementService::class);

        // 1. A fee that is not on any statement yet.
        $unbilled = $this->legacyBusiness();
        $this->pricing($unbilled);
        $this->chargedOrder($unbilled, now());
        $this->assertBlocked($unbilled, 'fees_not_yet_on_a_statement', $admin);

        // 2. An open (draft) statement.
        $draft = $this->legacyBusiness();
        $this->pricing($draft);
        $this->chargedOrder($draft, now());
        $statements->generateDraft($draft->id, $start, $start->copy()->addDay());
        $this->assertBlocked($draft, 'open_statements', $admin);

        // 3. A finalized statement that is not paid.
        $owing = $this->legacyBusiness();
        $this->pricing($owing);
        $this->chargedOrder($owing, now());
        $statement = $statements->finalize($statements->generateDraft($owing->id, $start, $start->copy()->addDay()), 'admin', 'close');
        $this->assertGreaterThan(0, $statement->outstanding_minor);
        $this->assertBlocked($owing, 'finalized_statements_with_balance', $admin);
        $this->assertSame($statement->outstanding_minor, $this->modes->readiness($owing->id)['outstanding_minor']);

        // 4. A payment claim waiting for verification (on an otherwise settled account).
        $claim = $this->legacyBusiness();
        app(CommercialPaymentService::class)->submit($claim->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'cash'], 'owner');
        $this->assertBlocked($claim, 'payment_claims_awaiting_verification', $admin);

        // 5. A completed order whose fee has not been worked out yet.
        $unprocessed = $this->legacyBusiness();
        $this->pricing($unprocessed);
        $this->openOrder($unprocessed, 500)->update(['status' => 'completed', 'completed_at' => now()]);
        $this->assertBlocked($unprocessed, 'completed_orders_without_a_fee_record', $admin);

        // Refusing changes nothing: no mode row, and every legacy record is exactly where it was.
        $this->assertSame(0, BusinessBillingMode::query()->count());
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $owing->id)->count());
    }

    public function test_a_settled_weekly_restaurant_moves_once_keeps_its_history_and_it_stays_readable(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        Carbon::setTestNow(now()->startOfDay()->addHours(12));
        $business = $this->legacyBusiness();
        $this->pricing($business);
        $this->chargedOrder($business, now()->subMinutes(5)); // finished minutes ago, so the old price can end now
        $start = now()->startOfDay();
        $statements = app(CommercialStatementService::class);
        $statement = $statements->finalize($statements->generateDraft($business->id, $start, $start->copy()->addDay()), 'admin', 'close');
        app(CommercialCollectionService::class)->record($business->id, $statement->id, (int) $statement->final_payable_minor, ['idempotency_key' => 'paid-in-full']);

        $before = json_encode(app(CommercialReadService::class)->statement($business, $statement->id));
        $counts = fn () => [
            DB::table('business_billing_statements')->count(), DB::table('business_billing_statement_items')->count(),
            DB::table('commercial_billing_collections')->count(), DB::table('order_billing_entries')->count(),
        ];
        $historyBefore = $counts();
        $this->assertTrue($this->modes->readiness($business->id)['eligible']);

        $this->assertThrowsAccounting('COMMERCIAL_BILLING_MODE_REASON_REQUIRED', fn () => $this->modes->switchToPrepaid($business->id, (string) $admin->id, ' '));
        $this->assertThrowsAccounting('COMMERCIAL_BILLING_MODE_FORBIDDEN', fn () => $this->modes->switchToPrepaid($business->id, (string) User::factory()->create()->id, 'Not an admin'));
        $mode = $this->modes->switchToPrepaid($business->id, (string) $admin->id, 'All weekly bills settled', 'payg_terms');
        $again = $this->modes->switchToPrepaid($business->id, (string) $admin->id, 'Repeated', 'payg_terms');

        $this->assertSame($mode->id, $again->id);
        $this->assertSame('switched', $mode->source);
        $this->assertSame(true, $mode->readiness_snapshot['eligible']);
        $this->assertSame($historyBefore, $counts());
        $this->assertSame($before, json_encode(app(CommercialReadService::class)->statement($business, $statement->id)));
        $this->assertSame('paid', BusinessBillingStatement::withoutGlobalScopes()->find($statement->id)->collection_status);
        $this->assertSame(1, DB::table('commercial_audit_records')->where('business_id', $business->id)->where('action', 'billing_mode_switched_to_prepaid')->count());

        // From now on it is prepaid: no new statements, but the finalized one can still be fetched the same way.
        $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENTS', fn () => $statements->generateDraft($business->id, $start->copy()->addDays(2), $start->copy()->addDays(3)));
        $this->assertSame($statement->id, $statements->generateDraft($business->id, $start, $start->copy()->addDay())->id);
    }

    public function test_the_readiness_and_switch_commands_report_and_change_only_what_they_say(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owing = $this->legacyBusiness();
        $this->pricing($owing);
        $this->chargedOrder($owing, now());
        $ready = $this->legacyBusiness();
        $this->pricing($ready);

        $this->assertSame(0, Artisan::call('commercial:payg-readiness'));
        $output = Artisan::output();
        $this->assertStringContainsString($owing->id, $output);
        $this->assertStringContainsString($ready->id, $output);
        $this->assertStringContainsString('READY', $output);
        $this->assertStringContainsString('Nothing was changed', $output);
        $this->assertSame(0, BusinessBillingMode::query()->count());

        $this->assertSame(1, Artisan::call('commercial:payg-switch', ['business' => $owing->id, '--actor' => (string) $admin->id, '--reason' => 'Try', '--pricing' => 'payg']));
        $this->assertStringContainsString('COMMERCIAL_BILLING_MODE_NOT_READY', Artisan::output());
        $this->assertSame(0, Artisan::call('commercial:payg-switch', ['business' => $ready->id, '--actor' => (string) $admin->id, '--reason' => 'Dry', '--pricing' => 'payg', '--dry-run' => true]));
        $this->assertSame(0, BusinessBillingMode::query()->count());
        $this->assertSame(0, Artisan::call('commercial:payg-switch', ['business' => $ready->id, '--actor' => (string) $admin->id, '--reason' => 'Nothing owed', '--pricing' => 'payg']));
        $this->assertTrue($this->modes->isPrepaid($ready->id));
        $this->assertFalse($this->modes->isPrepaid($owing->id));
    }

    // ---- corrections after review ---------------------------------------------------------------------------------

    public function test_a_weekly_restaurant_with_unfinished_orders_or_unposted_adjustments_cannot_move(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // An order still being prepared would complete later and be charged to nobody.
        $busy = $this->legacyBusiness();
        $this->pricing($busy);
        $this->openOrder($busy, 500);
        $this->assertBlocked($busy, 'orders_in_progress', $admin);

        // Once it is finished and its fee is on a settled statement, the restaurant can move.
        $cancelled = $this->legacyBusiness();
        $this->openOrder($cancelled, 500)->update(['status' => 'cancelled']);
        $this->assertSame(0, $this->modes->readiness($cancelled->id)['blockers']['orders_in_progress']);
        $this->assertTrue($this->modes->readiness($cancelled->id)['eligible']);

        // A test order never blocks.
        $tested = $this->legacyBusiness();
        $this->openOrder($tested, 500)->update(['is_test' => true]);
        $this->assertTrue($this->modes->readiness($tested->id)['eligible']);

        // An adjustment that no statement has picked up yet is still an open obligation.
        $adjusted = $this->legacyBusiness();
        DB::table('billing_adjustments')->insert([
            'id' => (string) Str::uuid(), 'business_id' => $adjusted->id, 'adjustment_type' => 'manual_adjustment', 'amount_minor' => -500,
            'currency' => 'PKR', 'reason' => 'Goodwill credit', 'recorded_by_type' => 'user', 'recorded_by_id' => 'admin', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertBlocked($adjusted, 'adjustments_not_on_a_statement', $admin);
    }

    public function test_a_payment_claim_cannot_slip_in_beside_a_switch_to_prepaid(): void
    {
        $business = $this->legacyBusiness();
        $service = app(CommercialPaymentService::class);

        // The switch commits at the very moment the claim is waiting for the business lock: the mode row appears as the locked
        // business row is read. The claim must see it and be refused (checking the mode before taking the lock would let it through).
        $fired = false;
        Business::retrieved(function (Business $model) use (&$fired, $business): void {
            if ($fired || $model->id !== $business->id) {
                return;
            }
            $fired = true;
            DB::table('business_billing_modes')->insert([
                'id' => (string) Str::uuid(), 'business_id' => $business->id, 'mode' => 'prepaid_payg', 'source' => 'switched',
                'effective_from' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        try {
            $this->assertThrowsAccounting('COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS', fn () => $service->submit($business->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'cash'], 'owner'));
        } finally {
            Business::getEventDispatcher()->forget('eloquent.retrieved: '.Business::class);
        }
        $this->assertTrue($fired);
        $this->assertSame(0, DB::table('commercial_payments')->where('business_id', $business->id)->count());
    }

    public function test_approval_with_the_rollout_on_prices_and_marks_a_restaurant_prepaid_together_from_the_payg_terms(): void
    {
        $this->seed(PlanSeeder::class);
        $admin = User::factory()->create(['is_superadmin' => true]);

        // No weekly pricing template exists, yet the restaurant is never left unpriced: the PAYG terms always exist
        // (the launch defaults at least), and the pricing and the prepaid mode are created together.
        $first = $this->signUp('Unpriced Kitchen', 'unpriced@example.com');
        $response = $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$first->id}/approve", ['plan_id' => 'business', 'trial_days' => 14])->assertOk();
        $this->assertStringNotContainsString('WARNING', json_encode($response->json()));
        $this->assertTrue($this->modes->isPrepaid($first->id));
        $versions = DB::table('business_billing_pricing_versions')->where('business_id', $first->id)->orderBy('version')->get();
        $this->assertSame([0, 500], $versions->pluck('rate_basis_points')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([null, 10000], $versions->pluck('maximum_fee_minor')->map(fn ($v) => $v === null ? null : (int) $v)->all());

        // A weekly template does not change that: a prepaid restaurant is priced from the PAYG terms only.
        $this->configureTemplate();
        $second = $this->signUp('Priced Kitchen', 'priced@example.com');
        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$second->id}/approve", ['plan_id' => 'business', 'trial_days' => 14])->assertOk();
        $this->assertTrue($this->modes->isPrepaid($second->id));
        $this->assertSame(['payg_trial', 'payg_global'], DB::table('business_billing_pricing_versions')->where('business_id', $second->id)->orderBy('version')->pluck('pricing_source')->all());
    }

    public function test_prepaid_billing_is_off_by_default_and_while_off_nothing_changes_for_anyone(): void
    {
        // The shipped default (no environment value) is off.
        putenv('COMMERCIAL_PREPAID_BILLING_ENABLED');
        unset($_ENV['COMMERCIAL_PREPAID_BILLING_ENABLED'], $_SERVER['COMMERCIAL_PREPAID_BILLING_ENABLED']);
        $this->assertFalse((require base_path('config/commercial_billing.php'))['prepaid_enabled']);

        config(['commercial_billing.prepaid_enabled' => false]);
        $this->seed(PlanSeeder::class);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->configureTemplate();

        // A NEW restaurant is never approved onto weekly billing: with the rollout off the approval is refused and nothing is written.
        $new = $this->signUp('Weekly Forever Kitchen', 'weekly@example.com');
        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$new->id}/approve", ['plan_id' => 'business', 'trial_days' => 14])
            ->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');
        $this->assertSame('pending', $new->fresh()->approval_status);
        $this->assertSame(0, DB::table('business_billing_pricing_versions')->where('business_id', $new->id)->count());
        $this->assertSame(0, BusinessBillingMode::query()->count());
        $new = $this->legacyBusiness();      // an EXISTING weekly restaurant keeps working unchanged
        $this->pricing($new);

        // The manual switch is refused, the wallet stays closed, and weekly statements still work.
        $existing = $this->legacyBusiness();
        $this->assertThrowsAccounting('COMMERCIAL_PREPAID_DISABLED', fn () => $this->modes->switchToPrepaid($existing->id, (string) $admin->id, 'Too early'));
        $this->assertSame(1, Artisan::call('commercial:payg-switch', ['business' => $existing->id, '--actor' => (string) $admin->id, '--reason' => 'Too early']));
        $this->assertStringContainsString('COMMERCIAL_PREPAID_DISABLED', Artisan::output());
        $this->assertNull($this->modes->assignToNewBusiness($existing));
        $this->assertSame(0, BusinessBillingMode::query()->count());

        $this->chargedOrder($new, now());
        $start = now()->startOfDay();
        $this->assertSame(BusinessBillingStatement::STATUS_OPEN, app(CommercialStatementService::class)->generateDraft($new->id, $start, $start->copy()->addDay())->statement_status);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $new->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->assertSame('pending_verification', app(CommercialPaymentService::class)->submit($new->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'cash'], (string) $owner->id)->status);
    }

    public function test_both_payment_paths_take_the_same_lock_on_a_reference(): void
    {
        $spy = new class extends ReferenceClaimLock
        {
            /** @var array<int, string> */
            public array $keys = [];

            public function acquire(string $method, string $reference): string
            {
                return $this->keys[] = parent::acquire($method, $reference);
            }
        };
        $this->app->instance(ReferenceClaimLock::class, $spy);

        $prepaid = $this->legacyBusiness();
        $this->modes->assignToNewBusiness($prepaid);
        $weekly = $this->legacyBusiness();
        $owner = User::factory()->create();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==');

        app(WalletTopUpService::class)->submit($prepaid, ['amount_minor' => 50_000, 'payment_method' => 'jazzcash', 'reference' => 'TID 123-456', 'idempotency_key' => 'lock-1'], UploadedFile::fake()->createWithContent('p.png', $png), (string) $owner->id);
        $this->assertThrowsAccounting('COMMERCIAL_PAYMENT_REFERENCE_ALREADY_CLAIMED', fn () => app(CommercialPaymentService::class)->submit($weekly->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'jazzcash', 'external_reference' => 'tid123456'], 'owner'));

        $this->assertSame(['jazzcash:TID123456', 'jazzcash:TID123456'], $spy->keys);
    }

    public function test_weekly_payments_and_prepaid_top_ups_still_work_for_their_own_restaurants(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $weekly = $this->legacyBusiness();
        $this->pricing($weekly);
        $this->chargedOrder($weekly, now());
        $start = now()->startOfDay();
        $statements = app(CommercialStatementService::class);
        $statement = $statements->finalize($statements->generateDraft($weekly->id, $start, $start->copy()->addDay()), 'admin', 'close');
        $payments = app(CommercialPaymentService::class);

        // Weekly: submit, verify against the statement, reverse.
        $payment = $payments->submit($weekly->id, ['amount_minor' => (int) $statement->final_payable_minor, 'currency' => 'PKR', 'payment_method' => 'raast', 'external_reference' => 'WEEKLY-REF-1'], (string) $owner->id);
        $verified = $payments->verify($payment->id, [['statement_id' => $statement->id, 'amount_minor' => (int) $statement->final_payable_minor]], (string) $admin->id);
        $this->assertSame(CommercialPayment::STATUS_VERIFIED, $verified->status);
        $this->assertSame('paid', BusinessBillingStatement::withoutGlobalScopes()->find($statement->id)->collection_status);
        $payments->reverse($payment->id, 'Bank recall', (string) $admin->id);
        $this->assertSame(CommercialPayment::STATUS_REVERSED, $payment->fresh()->status);

        // Prepaid: a top-up is submitted and verified into the wallet.
        $prepaid = $this->legacyBusiness();
        $this->modes->assignToNewBusiness($prepaid);
        $topUp = app(WalletTopUpService::class)->submit($prepaid, ['amount_minor' => 50_000, 'payment_method' => 'bank_transfer', 'reference' => 'PREPAID-REF-1', 'idempotency_key' => 'reg-1'],
            UploadedFile::fake()->createWithContent('p.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==')), (string) $owner->id);
        app(WalletTopUpService::class)->verify($topUp->id, (string) $admin->id);
        $this->assertSame(50_000, app(WalletService::class)->summary($prepaid->id)['balance_minor']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function assertBlocked(Business $business, string $blocker, User $admin): void
    {
        $readiness = $this->modes->readiness($business->id);
        $this->assertFalse($readiness['eligible'], $blocker);
        $this->assertGreaterThan(0, $readiness['blockers'][$blocker], $blocker);
        $this->assertThrowsAccounting('COMMERCIAL_BILLING_MODE_NOT_READY', fn () => $this->modes->switchToPrepaid($business->id, (string) $admin->id, 'Try to move', 'payg_terms'));
        $this->assertFalse($this->modes->isPrepaid($business->id));
    }

    private function signUp(string $name, string $email): Business
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner '.$name, 'email' => $email, 'password' => 'Password123!', 'business_name' => $name,
            'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad', 'phone' => '+9230011'.random_int(10000, 99999),
        ])->assertStatus(201);

        return Business::where('name', $name)->firstOrFail();
    }

    private function configureTemplate(): void
    {
        CommercialBillingPlatformSetting::updateOrCreate(['id' => CommercialBillingPlatformSetting::SINGLETON_ID], [
            'default_rate_basis_points' => 300, 'default_billable_sources' => ['whatsapp_ai', 'table_qr', 'web'],
            'default_eligible_components' => ['items', 'delivery'], 'default_discount_treatment' => 'after_discount',
            'pdf_generation_enabled' => false, 'reminders_enabled' => true,
        ]);
    }

    private function legacyBusiness(string $timezone = 'UTC'): Business
    {
        return Business::create([
            'name' => 'Cutover '.uniqid(), 'slug' => 'cutover-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
            'timezone' => $timezone, 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    /** @param array<int, string> $sources */
    private function pricing(Business $business, ?Carbon $from = null, array $sources = ['web']): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000, 'billable_sources' => $sources, 'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR',
            'effective_from' => $from ?? now()->subWeek(),
        ]);
    }

    private function openOrder(Business $business, int $itemsPkr, string $source = 'web'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cutover Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $amount = number_format($itemsPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'CUT-'.uniqid(), 'status' => 'confirmed',
            'fulfillment_type' => 'delivery', 'subtotal' => $amount, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $amount,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $source, 'is_test' => false, 'placed_at' => now()->subHour(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Meal', 'unit_price' => $amount, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $amount]);

        return $order->fresh('items');
    }

    private function chargedOrder(Business $business, Carbon $completedAt): OrderBillingEntry
    {
        $order = $this->openOrder($business, 100);
        $order->update(['status' => 'completed', 'completed_at' => $completedAt, 'placed_at' => $completedAt->copy()->subHour()]);

        return app(CommercialOrderBillingService::class)->process($order->id);
    }

    private function assertThrowsAccounting(string $code, callable $action): void
    {
        try {
            $action();
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith($code, $exception->getMessage());

            return;
        }

        $this->fail("Expected {$code}.");
    }

    /** @param class-string<\Throwable> $class */
    private function assertThrowsAny(string $class, callable $action): void
    {
        try {
            $action();
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($class, $exception);

            return;
        }

        $this->fail("Expected {$class}.");
    }
}
