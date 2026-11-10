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

    private function faqPayload(): array
    {
        return ['question' => 'Do you deliver?', 'answer' => 'Yes, across the city.', 'category' => 'Delivery'];
    }

    /** Reads and real writes on both core features, so the test proves mutations and not only page loads. */
    private function assertCoreFeaturesWork(User $user, Business $business): void
    {
        $this->assertPremiumOpen($user, $business);
        $faq = $this->as($user, $business)->postJson('/api/v1/knowledge/faqs', $this->faqPayload())->assertCreated()->json('data.id');
        $this->as($user, $business)->putJson('/api/v1/knowledge/faqs/'.$faq, ['question' => 'Do you deliver?', 'answer' => 'Yes, everywhere.'])->assertOk();
        $this->as($user, $business)->deleteJson('/api/v1/knowledge/faqs/'.$faq)->assertOk();
        $this->as($user, $business)->patchJson('/api/v1/workspace', ['ai_instructions' => 'Be brief and friendly.'])->assertOk();
        $this->assertSame('Be brief and friendly.', $business->fresh()->metadata['ai_instructions']);
    }

    // ---- prepaid core features ------------------------------------------------------------------------------------------------

    public function test_a_prepaid_restaurant_keeps_knowledge_and_analytics_with_an_empty_wallet_before_and_after_the_trial(): void
    {
        foreach ([5, -3] as $trialDays) {
            // On any legacy plan, including one that omits these features.
            foreach (['Business', 'Starter'] as $plan) {
                [$owner, $business] = $this->restaurant(prepaid: true, trialDays: $trialDays, plan: $plan);
                $this->assertSame(0, app(WalletService::class)->summary($business->id)['available_minor']);
                $this->assertCoreFeaturesWork($owner, $business);
            }
        }

        // A funded wallet changes nothing for these features.
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3);
        $this->fund($business, 10_000_000);
        $this->assertCoreFeaturesWork($owner, $business);
    }

    public function test_an_entitled_active_trial_restaurant_uses_premium_apis_without_wallet_funds(): void
    {
        foreach ([true, false] as $prepaid) {
            [$owner, $business] = $this->restaurant(prepaid: $prepaid, trialDays: 5);
            $this->assertPremiumOpen($owner, $business);
        }
    }

    public function test_the_wallet_only_limits_new_paid_whatsapp_ai_orders(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3);
        $this->assertCoreFeaturesWork($owner, $business);

        $policy = app(BusinessAccessPolicy::class);
        $status = $policy->status($business->fresh());
        $this->assertSame(['prepaid', 'expired', 'insufficient', false, 'PREPAID_TOP_UP_REQUIRED'], [
            $status['billing_mode'], $status['trial_state'], $status['wallet_state'], $status['new_ai_orders_permitted'], $status['reason_code'],
        ]);
        $this->assertFalse($business->fresh()->isAiEnabled(), 'New paid WhatsApp AI orders stay blocked with an empty wallet.');

        // A pending claim is not funds; verified funds restore AI ordering.
        $this->fund($business, 10_000_000, WalletTopUp::STATUS_PENDING);
        $this->assertFalse($business->fresh()->isAiEnabled());
        $this->fund($business, $policy->maximumExposureMinor($business));
        $this->assertTrue($business->fresh()->isAiEnabled());
    }

    public function test_a_weekly_restaurant_keeps_its_plan_based_entitlements(): void
    {
        [$owner, $starter] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Starter');
        $this->assertPremiumLocked($owner, $starter, 'FEATURE_NOT_ENTITLED');
        $this->as($owner, $starter)->getJson('/api/v1/analytics/overview')->assertJsonPath('error.message', 'This feature is not included in your current plan.');
        $this->as($owner, $starter)->patchJson('/api/v1/workspace', ['ai_instructions' => 'x'])->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');

        [$owner2, $business] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Business');
        $this->assertPremiumOpen($owner2, $business);
    }

    public function test_an_explicit_superadmin_disable_stays_effective_for_prepaid_and_an_enable_still_works_for_weekly(): void
    {
        // Prepaid: a deliberate switch-off wins over the prepaid core access.
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3);
        $business->setFeatureOverride('analytics', false, 'abuse');
        $business->setFeatureOverride('knowledge_faqs', false, 'abuse');
        $business->save();
        $business = $business->fresh();
        $this->assertPremiumLocked($owner, $business, 'FEATURE_NOT_ENTITLED');
        $this->as($owner, $business)->patchJson('/api/v1/workspace', ['name' => 'Renamed Hub', 'ai_instructions' => 'x'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
        $this->assertNotSame('Renamed Hub', $business->fresh()->name, 'A mixed request must not be partly applied.');
        $this->as($owner, $business)->patchJson('/api/v1/workspace', ['name' => 'Renamed Hub'])->assertOk(); // operations unaffected
        $flags = $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk()->json('data.features');
        $this->assertSame([false, false], [$flags['analytics'], $flags['knowledge_faqs']]);

        // One feature off, the other still on.
        [$owner2, $partial] = $this->restaurant(prepaid: true, trialDays: -3);
        $partial->setFeatureOverride('analytics', false, 'abuse');
        $partial->save();
        $this->as($owner2, $partial->fresh())->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
        $this->as($owner2, $partial->fresh())->getJson('/api/v1/knowledge/faqs')->assertOk();

        // Weekly: the old override behaviour is unchanged (enable on a Starter plan, disable on Business).
        [$owner3, $granted] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Starter');
        $granted->setFeatureOverride('analytics', true, 'support grant');
        $granted->setFeatureOverride('knowledge_faqs', true, 'support grant');
        $granted->save();
        $this->assertPremiumOpen($owner3, $granted->fresh());

        [$owner4, $disabled] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Business');
        $disabled->setFeatureOverride('analytics', false, 'abuse');
        $disabled->save();
        $this->as($owner4, $disabled->fresh())->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
    }

    public function test_pending_rejected_and_suspended_prepaid_restaurants_gain_nothing(): void
    {
        $policy = app(BusinessAccessPolicy::class);
        foreach ([['approval_status' => 'pending'], ['approval_status' => 'rejected'], ['is_active' => false]] as $state) {
            [$owner, $business] = $this->restaurant(prepaid: true, trialDays: 5);
            $business->forceFill($state)->save();
            $business = $business->fresh();

            $this->assertSame('PREMIUM_ACCESS_RESTRICTED', $policy->premiumFeatureDenial($business, 'analytics'));
            $this->assertSame('PREMIUM_ACCESS_RESTRICTED', $policy->premiumFeatureDenial($business, 'knowledge_faqs'));
            $this->as($owner, $business)->getJson('/api/v1/analytics/overview')->assertStatus(403);
            $this->as($owner, $business)->getJson('/api/v1/knowledge/faqs')->assertStatus(403);
            $this->as($owner, $business)->postJson('/api/v1/knowledge/faqs', $this->faqPayload())->assertStatus(403);
            $this->as($owner, $business)->patchJson('/api/v1/workspace', ['ai_instructions' => 'x'])->assertStatus(403);
            $this->assertArrayNotHasKey('ai_instructions', $business->fresh()->metadata ?? []);
        }
    }

    // ---- the assistant instructions field ---------------------------------------------------------------------------------

    public function test_ai_instructions_follow_the_same_rule_and_operators_cannot_write_them(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');
        $this->as($owner, $business)->patchJson('/api/v1/workspace', ['name' => 'Renamed Hub', 'ai_instructions' => 'Always upsell'])->assertOk();
        $fresh = $business->fresh();
        $this->assertSame(['Renamed Hub', 'Always upsell'], [$fresh->name, $fresh->metadata['ai_instructions']]);

        // The existing size limit still applies.
        $this->as($owner, $business)->patchJson('/api/v1/workspace', ['ai_instructions' => str_repeat('a', 2001)])->assertStatus(422);

        // Role restrictions are unchanged.
        [$operator, $opBusiness] = $this->restaurant(prepaid: true, trialDays: -3, role: 'operator');
        $this->as($operator, $opBusiness)->patchJson('/api/v1/workspace', ['ai_instructions' => 'x'])->assertStatus(403);
    }

    public function test_operational_settings_stay_editable_on_every_plan_and_wallet_state(): void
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

    public function test_orders_inbox_wallet_billing_and_the_workspace_stay_open_with_an_empty_wallet(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');

        $this->as($owner, $business)->getJson('/api/v1/restaurant/orders')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/conversations')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet/topups')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/receiving-accounts')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk()->assertJsonPath('data.features.analytics', true)->assertJsonPath('data.features.knowledge_faqs', true);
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

        // Weekly Starter: the plan decides. Prepaid Starter: core features are on. /auth/me, login and the workspace agree.
        [$starterOwner] = $this->restaurant(prepaid: false, trialDays: 5, plan: 'Starter');
        $me = $this->actingAs($starterOwner)->getJson('/api/v1/auth/me')->assertOk()->json('data.businesses.0.features');
        $this->assertSame([false, false], [$me['analytics'], $me['knowledge_faqs']]);
        $this->assertArrayHasKey('broadcast', $me);

        [$prepaidOwner, $prepaid] = $this->restaurant(prepaid: true, trialDays: -3, plan: 'Starter');
        $me = $this->actingAs($prepaidOwner)->getJson('/api/v1/auth/me')->assertOk()->json('data.businesses.0.features');
        $workspace = $this->as($prepaidOwner, $prepaid)->getJson('/api/v1/workspace')->assertOk()->json('data.features');
        $this->assertSame([true, true], [$me['analytics'], $me['knowledge_faqs']]);
        $this->assertSame([$me['analytics'], $me['knowledge_faqs']], [$workspace['analytics'], $workspace['knowledge_faqs']]);
        $this->assertFalse($me['broadcast']);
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
