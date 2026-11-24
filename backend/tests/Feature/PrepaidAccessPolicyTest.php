<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletTopUp;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/** An expired trial no longer locks a prepaid restaurant out; weekly and unapproved restaurants keep their restrictions. */
class PrepaidAccessPolicyTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private const PASSWORD = 'Password123!';

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWalletReceivingAccounts();
        Storage::fake('local');
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    /** @return array{0: User, 1: Business} */
    private function restaurant(bool $prepaid, ?int $trialDays = -3, string $approval = 'approved', bool $active = true, string $role = 'owner'): array
    {
        $business = Business::create([
            'name' => 'Access '.++$this->seq.' '.uniqid(), 'slug' => 'access-'.$this->seq.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'plan' => 'Business', 'is_active' => $active, 'approval_status' => $approval,
            'metadata' => ['ai_active' => true],
        ]);
        $business->forceFill(['trial_ends_at' => $trialDays === null ? null : now()->addDays($trialDays), 'ai_enabled' => true])->save();
        $user = User::factory()->create(['password' => bcrypt(self::PASSWORD), 'email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        if ($prepaid) {
            app(BillingModeService::class)->assignToNewBusiness($business);
            $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        }

        return [$user, $business->fresh()];
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
    }

    private function exposure(Business $business): int
    {
        return (int) app(BusinessAccessPolicy::class)->admissionFloorMinor($business);
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    private function login(User $user)
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);
    }

    // ---- 1. login and /auth/me --------------------------------------------------------------------------------------

    public function test_an_expired_prepaid_owner_logs_in_and_still_sees_the_workspace_with_an_access_status(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true);
        $this->assertTrue($business->isTrialExpired());

        $this->login($owner)->assertOk()->assertJsonPath('data.business.id', $business->id);

        $me = $this->actingAs($owner)->getJson('/api/v1/auth/me')->assertOk();
        $me->assertJsonPath('data.businesses.0.id', $business->id)
            ->assertJsonPath('data.businesses.0.access', [
                'billing_mode' => 'prepaid', 'trial_state' => 'expired', 'wallet_state' => 'insufficient',
                'new_ai_orders_permitted' => false, 'paid_features_restricted' => true, 'reason_code' => 'PREPAID_TOP_UP_REQUIRED',
            ]);
    }

    public function test_a_prepaid_restaurant_is_not_made_weekly_by_an_empty_wallet_or_the_rollout_switch(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true);
        config(['commercial_billing.prepaid_enabled' => false]);

        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        $this->login($owner)->assertOk();
        $this->assertSame('prepaid', app(BusinessAccessPolicy::class)->status($business)['billing_mode']);
    }

    public function test_a_weekly_restaurant_with_an_expired_trial_is_still_locked_out(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: false);

        $this->login($owner)->assertStatus(403)->assertJsonPath('error.code', 'TRIAL_EXPIRED');
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet')->assertStatus(403)->assertJsonPath('error.code', 'TRIAL_EXPIRED');
        $this->assertSame('TRIAL_EXPIRED', app(BusinessAccessPolicy::class)->status($business)['reason_code']);
    }

    public function test_unapproved_and_suspended_restaurants_stay_blocked_even_when_prepaid_and_expired(): void
    {
        [$pendingOwner] = $this->restaurant(prepaid: true, approval: 'pending');
        $this->login($pendingOwner)->assertStatus(403)->assertJsonPath('error.code', 'REGISTRATION_PENDING');

        [$rejectedOwner] = $this->restaurant(prepaid: true, approval: 'rejected');
        $this->login($rejectedOwner)->assertStatus(403)->assertJsonPath('error.code', 'REGISTRATION_REJECTED');

        [$suspendedOwner, $suspended] = $this->restaurant(prepaid: true, active: false);
        $this->login($suspendedOwner)->assertStatus(403)->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');
        $this->as($suspendedOwner, $suspended)->getJson('/api/v1/billing/wallet')->assertStatus(403)->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');
        $this->assertSame(['ACCOUNT_SUSPENDED', true], [app(BusinessAccessPolicy::class)->status($suspended)['reason_code'], app(BusinessAccessPolicy::class)->status($suspended)['paid_features_restricted']]);
    }

    // ---- 2. billing and top-ups ---------------------------------------------------------------------------------------

    public function test_an_expired_prepaid_owner_can_view_billing_and_submit_a_top_up_that_is_not_yet_funds(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true);

        $this->as($owner, $business)->getJson('/api/v1/billing/wallet')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/orders')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk();

        $png = (base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '').'x';
        $this->as($owner, $business)->post('/api/v1/billing/wallet/topups', [
            'amount_minor' => 5_000_000, 'payment_method' => 'jazzcash', 'reference' => 'JC-ACCESS-1', 'idempotency_key' => 'k-access-1',
            'file' => UploadedFile::fake()->createWithContent('proof.png', $png),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', WalletTopUp::STATUS_PENDING);

        // 3. A pending claim is not usable funds: access and AI are unchanged.
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['available_minor']);
        $this->assertSame('insufficient', app(BusinessAccessPolicy::class)->status($business)['wallet_state']);
        $this->assertFalse($business->fresh()->isAiEnabled());
    }

    // ---- 4/5. funds decide new AI orders -------------------------------------------------------------------------------

    public function test_verified_available_funds_restore_ai_ordering_and_insufficient_or_held_funds_do_not(): void
    {
        [, $business] = $this->restaurant(prepaid: true);
        $policy = app(BusinessAccessPolicy::class);
        $needed = $this->exposure($business);
        $this->assertGreaterThan(0, $needed);
        $this->assertLessThan(PHP_INT_MAX, $needed);

        if ($needed > 1) {
            $this->fund($business, $needed - 1);
        }
        $this->assertFalse($business->fresh()->isAiEnabled(), 'below the admission floor (an empty wallet for the launch terms, whose floor is 1 paisa)');

        $this->fund($business, 1);
        $business = $business->fresh();
        $this->assertTrue($business->isAiEnabled());
        $status = $policy->status($business);
        $this->assertSame(['sufficient', true, false, 'PREPAID_FUNDED'], [$status['wallet_state'], $status['new_ai_orders_permitted'], $status['paid_features_restricted'], $status['reason_code']]);

        // Funds held for other open orders are not available: the check uses available funds, not the balance.
        app(WalletService::class)->reserve($business->id, 1, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-other');
        $this->assertFalse($business->fresh()->isAiEnabled());
        $this->assertSame('PREPAID_TOP_UP_REQUIRED', $policy->status($business->fresh())['reason_code']);
    }

    public function test_funded_expired_prepaid_still_respects_ai_entitlement_and_the_admin_switch(): void
    {
        [, $business] = $this->restaurant(prepaid: true);
        $this->fund($business, 10_000_000);
        $this->assertTrue($business->fresh()->isAiEnabled());

        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['ai_active' => false])])->save();
        $this->assertFalse($business->fresh()->isAiEnabled(), 'AI switched off for the restaurant stays off.');

        // Phase 6 (contract S-5 / E-2): a PAYG restaurant's AI is a core entitlement, not a plan feature, so having no plan does
        // not remove it. Funds still never create an entitlement: an explicit SuperAdmin switch-off stays off whatever the wallet.
        [, $planless] = $this->restaurant(prepaid: true);
        $planless->forceFill(['plan' => null])->save();
        $planless->forceFill(['metadata' => ['ai_active' => true, 'plan' => null]])->save();
        $this->fund($planless, 10_000_000);
        $this->assertTrue($planless->fresh()->hasFeature('ai_bot'), 'no plan: still core for PAYG');
        $planless->fresh()->setFeatureOverride('ai_bot', false, 'Switched off');
        $this->assertFalse($planless->fresh()->hasFeature('ai_bot'));
        $this->assertFalse($planless->fresh()->isAiEnabled(), 'Funds never create an AI entitlement.');
    }

    public function test_a_weekly_restaurant_never_gets_the_bot_back_after_an_expired_trial_whatever_its_wallet(): void
    {
        [, $business] = $this->restaurant(prepaid: false);

        $this->assertFalse($business->isAiEnabled());
        $this->assertSame('not_applicable', app(BusinessAccessPolicy::class)->status($business)['wallet_state']);
    }

    // ---- 6. accepted orders and the inbox stay manageable ------------------------------------------------------------

    public function test_an_expired_unfunded_prepaid_owner_keeps_orders_and_the_inbox_but_new_ai_orders_stay_off(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true);

        $this->as($owner, $business)->getJson('/api/v1/restaurant/orders')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/conversations')->assertOk();
        $this->assertFalse($business->fresh()->isAiEnabled());
    }

    // ---- 7. QR / Web ---------------------------------------------------------------------------------------------------

    public function test_qr_and_web_stay_open_for_prepaid_after_expiry_but_not_for_weekly_or_suspended_restaurants(): void
    {
        [, $prepaid] = $this->restaurant(prepaid: true);
        $this->getJson('/api/v1/storefront/'.$prepaid->slug.'/menu')->assertOk();

        [, $weekly] = $this->restaurant(prepaid: false);
        $this->getJson('/api/v1/storefront/'.$weekly->slug.'/menu')->assertStatus(403)->assertJsonPath('error.code', 'TRIAL_EXPIRED');

        [, $suspended] = $this->restaurant(prepaid: true, active: false);
        $this->assertNotSame(200, $this->getJson('/api/v1/storefront/'.$suspended->slug.'/menu')->status());
    }

    // ---- 8. active trial -------------------------------------------------------------------------------------------------

    public function test_an_active_trial_keeps_its_current_behaviour_prepaid_or_weekly(): void
    {
        foreach ([true, false] as $prepaid) {
            [$owner, $business] = $this->restaurant(prepaid: $prepaid, trialDays: 5);

            $this->login($owner)->assertOk();
            $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk();
            $this->assertTrue($business->fresh()->isAiEnabled(), 'AI needs no funds during the trial.');
            $this->assertSame('TRIAL_ACTIVE', app(BusinessAccessPolicy::class)->status($business->fresh())['reason_code']);
        }
    }

    // ---- correction: expired subscription records and uncapped pricing ---------------------------------------------------------

    private function expiredSubscription(Business $business): void
    {
        $this->seed(PlanSeeder::class);
        Subscription::create([
            'business_id' => $business->id, 'plan_id' => (string) Plan::where('slug', 'business')->firstOrFail()->id, 'status' => 'expired',
            'billing_cycle' => 'monthly', 'amount' => 5000, 'currency' => 'PKR', 'starts_at' => now()->subMonths(2), 'current_period_ends_at' => now()->subMonth(),
        ]);
    }

    /** An explicit PAYG override for the restaurant, with or without a maximum fee. */
    private function override(Business $business, ?int $maxFeeMinor): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 300, 'minimum_fee_minor' => 500, 'maximum_fee_minor' => $maxFeeMinor,
            'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subDay(),
            'pricing_source' => 'payg_override',
        ]);
    }

    public function test_an_expired_subscription_record_no_longer_blocks_a_funded_prepaid_restaurant_but_missing_funds_still_do(): void
    {
        [, $business] = $this->restaurant(prepaid: true);
        $this->expiredSubscription($business);

        $this->assertFalse($business->fresh()->isAiEnabled(), 'No funds: still paused.');

        $this->fund($business, $this->exposure($business));
        $this->assertTrue($business->fresh()->isAiEnabled(), 'Verified available funds restore the bot.');
        $this->assertSame('PREPAID_FUNDED', app(BusinessAccessPolicy::class)->status($business->fresh())['reason_code']);
    }

    public function test_a_weekly_restaurant_with_an_expired_subscription_stays_paused_and_other_restrictions_hold(): void
    {
        [, $weekly] = $this->restaurant(prepaid: false);
        $this->expiredSubscription($weekly);
        $this->assertFalse($weekly->fresh()->isAiEnabled());

        // Phase 6 (contract S-5): a PAYG restaurant never depends on a subscription record or its expiry, so a running trial
        // with an expired (compatibility) subscription record keeps its bot. Before Phase 6 this paused it.
        [, $running] = $this->restaurant(prepaid: true, trialDays: 5);
        $this->expiredSubscription($running);
        $this->fund($running, 10_000_000);
        $this->assertTrue($running->fresh()->isAiEnabled());

        [, $disabled] = $this->restaurant(prepaid: true);
        $this->expiredSubscription($disabled);
        $this->fund($disabled, 10_000_000);
        $this->assertTrue($disabled->fresh()->isAiEnabled());
        $disabled->forceFill(['metadata' => array_merge($disabled->metadata ?? [], ['ai_active' => false])])->save();
        $this->assertFalse($disabled->fresh()->isAiEnabled(), 'AI switched off by the administrator stays off.');

        [, $suspended] = $this->restaurant(prepaid: true, active: false);
        $this->expiredSubscription($suspended);
        $this->fund($suspended, 10_000_000);
        $this->assertFalse(app(BusinessAccessPolicy::class)->expiredPrepaidMayTakeAiOrders($suspended->fresh()));
        $this->assertFalse($suspended->fresh()->isAiEnabled());
    }

    /**
     * Phase 3 (contract C-6): an uncapped price no longer fails closed with a synthetic PHP_INT_MAX exposure. Its admission floor
     * is its minimum fee (here PKR 5); each order's exact fee is then held when the order is created.
     */
    public function test_uncapped_pricing_admits_a_funded_restaurant_from_its_minimum_fee_and_capped_overrides_still_work(): void
    {
        [, $uncapped] = $this->restaurant(prepaid: true);
        $this->override($uncapped, null);
        $this->assertSame(500, $this->exposure($uncapped));
        $this->fund($uncapped, 499);
        $this->assertFalse($uncapped->fresh()->isAiEnabled());
        $status = app(BusinessAccessPolicy::class)->status($uncapped->fresh());
        $this->assertSame(['insufficient', 'PREPAID_TOP_UP_REQUIRED'], [$status['wallet_state'], $status['reason_code']]);
        $this->fund($uncapped, 1);
        $this->assertTrue($uncapped->fresh()->isAiEnabled());
        $status = app(BusinessAccessPolicy::class)->status($uncapped->fresh());
        $this->assertSame(['sufficient', 'PREPAID_FUNDED'], [$status['wallet_state'], $status['reason_code']]);

        // Phase 3 review: a capped price no longer needs its whole cap available — only the smallest fee an order can cost
        // (its PKR 5 minimum). The cap itself is unchanged and still bounds every fee.
        [, $capped] = $this->restaurant(prepaid: true);
        $this->override($capped, 2_000);
        $this->assertSame(500, $this->exposure($capped));
        $this->fund($capped, 499);
        $this->assertFalse($capped->fresh()->isAiEnabled());
        $this->fund($capped, 1);
        $this->assertTrue($capped->fresh()->isAiEnabled());

        // The standard capped launch terms (switch off, PKR 100 cap, no minimum): any positive balance admits the bot.
        [, $standard] = $this->restaurant(prepaid: true);
        $this->assertSame(1, $this->exposure($standard));
    }

    // ---- 10. tenant and role isolation -------------------------------------------------------------------------------------

    public function test_another_restaurants_owner_and_lower_roles_are_still_refused(): void
    {
        [$ownerA, $a] = $this->restaurant(prepaid: true);
        [, $b] = $this->restaurant(prepaid: true);

        $this->as($ownerA, $b)->getJson('/api/v1/billing/wallet')->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN_WORKSPACE');

        [$operator, $c] = $this->restaurant(prepaid: true, role: 'operator');
        $this->as($operator, $c)->getJson('/api/v1/billing/wallet')->assertStatus(403);
        $this->as($operator, $c)->post('/api/v1/billing/wallet/topups', [], ['Accept' => 'application/json'])->assertStatus(403);

        // The access block describes only the caller's own restaurants.
        $me = $this->actingAs($ownerA)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame([$a->id], collect($me->json('data.businesses'))->pluck('id')->all());
    }
}
