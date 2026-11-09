<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Paid features (analytics, knowledge) are enforced on the real API; operations and the wallet are never blocked by them. */
class PremiumFeatureLockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    /** @return array{0: User, 1: Business} */
    private function restaurant(bool $prepaid, int $trialDays, string $plan = 'Business', string $role = 'owner'): array
    {
        $business = Business::create([
            'name' => 'Lock '.++$this->seq.' '.uniqid(), 'slug' => 'lock-'.$this->seq.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'plan' => $plan, 'is_active' => true, 'approval_status' => 'approved', 'metadata' => ['ai_active' => true],
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
        ]);
        $business->forceFill(['trial_ends_at' => now()->addDays($trialDays)])->save();
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        if ($prepaid) {
            app(BillingModeService::class)->assignToNewBusiness($business);
        }

        return [$user, $business->fresh()];
    }

    private function fund(Business $business, int $amountMinor, string $status = WalletTopUp::STATUS_VERIFIED): void
    {
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => $status, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => $status === WalletTopUp::STATUS_VERIFIED ? now() : null,
            'verified_by_type' => $status === WalletTopUp::STATUS_VERIFIED ? 'user' : null, 'verified_by_id' => $status === WalletTopUp::STATUS_VERIFIED ? (string) $this->admin->id : null,
        ]);
        if ($status === WalletTopUp::STATUS_VERIFIED) {
            app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
        }
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    private function assertPremiumOpen(User $user, Business $business): void
    {
        $this->as($user, $business)->getJson('/api/v1/analytics/overview')->assertOk();
        $this->as($user, $business)->getJson('/api/v1/knowledge/faqs')->assertOk();
        $this->as($user, $business)->getJson('/api/v1/knowledge/sources')->assertOk();
    }

    private function assertPremiumLocked(User $user, Business $business, string $code): void
    {
        foreach ([
            ['getJson', '/api/v1/analytics/overview'], ['getJson', '/api/v1/restaurant/analytics'],
            ['getJson', '/api/v1/knowledge/faqs'], ['getJson', '/api/v1/knowledge/sources'],
            ['postJson', '/api/v1/knowledge/faqs'], ['postJson', '/api/v1/knowledge/sources/website'],
            ['putJson', '/api/v1/knowledge/faqs/'.Str::uuid()], ['deleteJson', '/api/v1/knowledge/faqs/'.Str::uuid()],
            ['postJson', '/api/v1/knowledge/sources/'.Str::uuid().'/resync'], ['deleteJson', '/api/v1/knowledge/sources/'.Str::uuid()],
        ] as [$method, $url]) {
            $this->as($user, $business)->{$method}($url, [])->assertStatus(403)->assertJsonPath('error.code', $code);
        }
    }

    // ---- who may use paid features -----------------------------------------------------------------------------------------

    public function test_an_entitled_active_trial_restaurant_uses_premium_apis_without_wallet_funds(): void
    {
        foreach ([true, false] as $prepaid) {
            [$owner, $business] = $this->restaurant(prepaid: $prepaid, trialDays: 5);
            $this->assertPremiumOpen($owner, $business);
        }
    }

    public function test_an_expired_prepaid_restaurant_needs_verified_available_funds(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3);

        $this->assertPremiumLocked($owner, $business, 'PREMIUM_ACCESS_RESTRICTED');

        // A pending claim is not funds.
        $this->fund($business, 10_000_000, WalletTopUp::STATUS_PENDING);
        $this->assertPremiumLocked($owner, $business, 'PREMIUM_ACCESS_RESTRICTED');

        // Verified funds that cover an order restore access.
        $this->fund($business, app(BusinessAccessPolicy::class)->maximumExposureMinor($business));
        $this->assertPremiumOpen($owner, $business);
    }

    public function test_funds_never_create_an_entitlement_and_the_refusal_says_the_plan_is_the_problem(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');
        $this->fund($business, 10_000_000);

        $this->assertPremiumLocked($owner, $business, 'FEATURE_NOT_ENTITLED');
        $this->as($owner, $business)->getJson('/api/v1/analytics/overview')->assertJsonPath('error.message', 'This feature is not included in your current plan.');

        // An unfunded, unentitled restaurant is also told it is the plan, never that funds would unlock it.
        [$owner2, $business2] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');
        $this->assertPremiumLocked($owner2, $business2, 'FEATURE_NOT_ENTITLED');
    }

    public function test_an_explicit_superadmin_override_is_respected_both_ways(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Starter');
        $this->assertPremiumLocked($owner, $business, 'FEATURE_NOT_ENTITLED');
        $business->setFeatureOverride('analytics', true, 'support grant');
        $business->setFeatureOverride('knowledge_faqs', true, 'support grant');
        $business->save();
        $this->assertPremiumOpen($owner, $business->fresh());

        [$owner2, $business2] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Business');
        $business2->setFeatureOverride('analytics', false, 'abuse');
        $business2->save();
        $this->as($owner2, $business2->fresh())->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
        $this->as($owner2, $business2->fresh())->getJson('/api/v1/knowledge/faqs')->assertOk();
    }

    public function test_the_wallet_message_appears_only_when_the_plan_already_grants_the_feature(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3);

        $this->as($owner, $business)->getJson('/api/v1/analytics/overview')->assertStatus(403)
            ->assertJsonPath('error.code', 'PREMIUM_ACCESS_RESTRICTED')
            ->assertJsonPath('error.message', 'Premium access is paused. Add verified wallet funds to restore eligible features.');
    }

    // ---- the assistant instructions field ---------------------------------------------------------------------------------

    public function test_ai_instructions_cannot_be_written_while_knowledge_is_restricted_and_the_request_is_refused_whole(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3);

        $this->as($owner, $business)->patchJson('/api/v1/workspace', ['name' => 'Renamed Hub', 'ai_instructions' => 'Always upsell'])
            ->assertStatus(403)->assertJsonPath('error.code', 'PREMIUM_ACCESS_RESTRICTED');
        $fresh = $business->fresh();
        $this->assertNotSame('Renamed Hub', $fresh->name, 'A mixed request must not be partly applied.');
        $this->assertArrayNotHasKey('ai_instructions', $fresh->metadata ?? []);

        [$starterOwner, $starter] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Starter');
        $this->as($starterOwner, $starter)->patchJson('/api/v1/workspace', ['ai_instructions' => 'x'])->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');

        // Entitled and funded: allowed.
        $this->fund($business, 10_000_000);
        $this->as($owner, $business)->patchJson('/api/v1/workspace', ['ai_instructions' => 'Always upsell'])->assertOk();
        $this->assertSame('Always upsell', $business->fresh()->metadata['ai_instructions']);
    }

    public function test_operational_settings_stay_editable_when_premium_is_locked(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');

        $this->as($owner, $business)->patchJson('/api/v1/workspace', [
            'name' => 'Renamed Hub', 'delivery_enabled' => false, 'prep_time_minutes' => 35,
            'delivery_zones' => [['name' => 'Zone A', 'fee' => 150, 'min_order' => 500]],
        ])->assertOk();
        $this->assertSame('Renamed Hub', $business->fresh()->name);
        $this->assertSame(35, (int) $business->fresh()->metadata['prep_time_minutes']);
    }

    // ---- nothing operational is blocked ----------------------------------------------------------------------------------------

    public function test_orders_inbox_wallet_billing_and_the_workspace_stay_open_while_premium_is_locked(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');

        $this->as($owner, $business)->getJson('/api/v1/restaurant/orders')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/conversations')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet/topups')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/receiving-accounts')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk()->assertJsonPath('data.features.analytics', false);
        $this->as($owner, $business)->getJson('/api/v1/table-ordering/settings')->assertOk();
        $this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_feature_flags_are_exposed_for_the_workspace_and_for_me(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Business');
        $features = $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk()->json('data.features');
        $this->assertTrue($features['analytics'] && $features['knowledge_faqs']);
        $this->assertArrayHasKey('broadcast', $features); // present (false unless the plan or an override grants it)

        [$starterOwner, $starter] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Starter');
        $me = $this->actingAs($starterOwner)->getJson('/api/v1/auth/me')->assertOk()->json('data.businesses.0.features');
        $this->assertSame([false, false], [$me['analytics'], $me['knowledge_faqs']]);
        $this->assertArrayHasKey('broadcast', $me);
    }

    // ---- tenants, roles, legacy ---------------------------------------------------------------------------------------------------

    public function test_other_tenants_roles_and_weekly_lockouts_are_unchanged(): void
    {
        [$ownerA] = $this->restaurant(prepaid: false, trialDays: 5);
        [, $b] = $this->restaurant(prepaid: false, trialDays: 5);
        $this->as($ownerA, $b)->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN_WORKSPACE');

        // Analytics stays owner/manager only.
        [$operator, $c] = $this->restaurant(prepaid: false, trialDays: 5, role: 'operator');
        $this->as($operator, $c)->getJson('/api/v1/analytics/overview')->assertStatus(403);
        $this->as($operator, $c)->getJson('/api/v1/knowledge/faqs')->assertOk();
        $this->as($operator, $c)->postJson('/api/v1/knowledge/faqs', [])->assertStatus(403);

        // A weekly restaurant with an expired trial is still locked out as a whole (not by the premium rule).
        [$weeklyOwner, $weekly] = $this->restaurant(prepaid: false, trialDays: -3);
        $this->as($weeklyOwner, $weekly)->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'TRIAL_EXPIRED');
    }

    public function test_superadmin_access_to_premium_apis_is_unchanged(): void
    {
        [, $business] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');

        $this->actingAs($this->admin)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/analytics/overview')->assertOk();
    }
}
