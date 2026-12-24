<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Subscriptions\FeatureGrantService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Models\Business;
use App\Models\BusinessFeatureGrant;
use App\Models\CommercialAuditRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Spec §7.5: complimentary feature grants, their resolver rules and the SuperAdmin endpoints. */
class FeatureGrantTest extends TestCase
{
    use EntitlementFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
        config(['commercial_billing.monthly.servicing_enabled' => true, 'services.baileys.requires_opt_in' => true]);
    }

    private function e(Business $b, string $feature): Entitlement
    {
        return app(EntitlementResolver::class)->resolve($b->fresh(), $feature);
    }

    private function grant(Business $b, string $feature, ?CarbonImmutable $expires = null): BusinessFeatureGrant
    {
        return app(FeatureGrantService::class)->grant($b, $feature, 'launch goodwill', $expires ?? CarbonImmutable::now()->addDays(30), $this->actor());
    }

    public function test_a_grant_adds_admin_granted_for_a_selectable_feature_the_plan_lacks(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $this->assertFalse($this->e($b, 'analytics')->allowed());
        $grant = $this->grant($b, 'analytics');
        $e = $this->e($b, 'analytics');
        $this->assertSame([Entitlement::ADMIN_GRANTED, Entitlement::SOURCE_ADMIN_GRANT], [$e->state, $e->source]);
        $this->assertTrue($e->allowed());
        $this->assertSame($grant->expires_at->toIso8601String(), $e->endsAt);
        $this->assertTrue($b->fresh()->hasFeature('analytics'));
    }

    public function test_a_grant_is_inert_at_and_after_its_expiry_boundary(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $expires = CarbonImmutable::now()->addDays(2);
        $this->grant($b, 'analytics', $expires);
        $this->travelTo($expires->subSecond());
        $this->assertTrue($this->e($b, 'analytics')->allowed(), 't-1s');
        $this->travelTo($expires);
        $this->assertFalse($this->e($b, 'analytics')->allowed(), 't: expiry is exclusive');
        $this->travelTo($expires->addSecond());
        $this->assertFalse($this->e($b, 'analytics')->allowed(), 't+1s');
    }

    public function test_a_revoked_grant_is_inert_and_revocation_is_audited_and_idempotent(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $grant = $this->grant($b, 'analytics');
        $service = app(FeatureGrantService::class);
        $service->revoke($b, $grant->id, 'granted by mistake', $this->actor());
        $service->revoke($b, $grant->id, 'again', $this->actor());
        $this->assertFalse($this->e($b, 'analytics')->allowed());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'feature_grant.revoked')->count());
        $this->assertSame('granted by mistake', $grant->fresh()->revoke_reason);
    }

    public function test_a_grant_never_works_when_the_subscription_is_expired_or_cancelled_or_the_account_is_suspended(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $this->grant($b, 'analytics');
        $b->forceFill(['is_active' => false])->save();
        $this->assertSame('ACCOUNT_NOT_OPERATIONAL', $this->e($b, 'analytics')->reasonCode);
        $b->forceFill(['is_active' => true])->save();
        $this->travelTo(CarbonImmutable::now()->addMonths(3));                                              // the subscription lapses (grant is still unexpired)
        $e = $this->e($b, 'analytics');
        $this->assertSame([false, 'SUBSCRIPTION_INACTIVE'], [$e->allowed(), $e->reasonCode]);
    }

    public function test_dependencies_must_be_entitled(): void
    {
        $b = $this->subscribed('active', ['web_ordering', 'meta_cloud_api', 'whatsapp_gateway']);                // no ai_bot in the plan
        $this->grant($b, 'order_placement');                                                                 // order_placement depends on ai_bot
        $this->assertFalse($this->e($b, 'order_placement')->allowed());
        $this->grant($b, 'ai_bot');                                                                          // now the dependency is entitled by a grant
        $this->assertTrue($this->e($b, 'ai_bot')->allowed());
        $this->assertTrue($this->e($b, 'order_placement')->allowed());
    }

    /**
     * Contract (spec 7.5, D-14): a grant adds an entitlement ONLY for a feature that is implemented, plan-selectable and not opt-in, and only while
     * every dependency is entitled. This test pins the refusals against the catalog's classes: opt-in (baileys_gateway), unavailable (broadcast),
     * unknown, `included` but not selectable (voice_ordering: not offered) and `mandatory` (catalog_sync: never a choice). table_ordering is
     * deliberately NOT here any more: Phase 2 released it as configurable and plan-selectable, so refusing it would contradict the contract
     * (see test_table_ordering_became_grantable_when_it_became_plan_selectable and the catalog sweep below).
     */
    public function test_opt_in_unavailable_unknown_and_non_selectable_features_cannot_be_granted(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        foreach (['baileys_gateway', 'broadcast', 'no_such_feature', 'voice_ordering', 'catalog_sync'] as $feature) {
            try {
                $this->grant($b, $feature);
                $this->fail("{$feature} must not be grantable");
            } catch (SubscriptionException $e) {
                $this->assertSame('FEATURE_NOT_GRANTABLE', $e->errorCode, $feature);
            }
        }
        // Even a row written around the service stays inert in the resolver: it never produces an admin grant.
        foreach (['baileys_gateway', 'broadcast', 'voice_ordering', 'catalog_sync'] as $feature) {
            BusinessFeatureGrant::create(['business_id' => $b->id, 'feature_key' => $feature, 'reason' => 'forced row', 'expires_at' => now()->addDay(), 'granted_by_id' => $this->actor()]);
        }
        $this->assertFalse($this->e($b, 'baileys_gateway')->allowed());
        $this->assertSame(Entitlement::UNAVAILABLE, $this->e($b, 'broadcast')->state);
        foreach (['voice_ordering', 'catalog_sync'] as $feature) {
            $this->assertNotSame(Entitlement::ADMIN_GRANTED, $this->e($b, $feature)->state, "{$feature}: a forced row never becomes a grant");
            $this->assertNotSame(Entitlement::SOURCE_ADMIN_GRANT, $this->e($b, $feature)->source, $feature);
        }
        $this->assertFalse($this->e($b, 'table_ordering')->allowed(), 'not in the plan and never granted: still not entitled');
    }

    public function test_table_ordering_became_grantable_when_it_became_plan_selectable(): void
    {
        $b = $this->subscribed('active', ['ai_bot', 'public_storefront']);   // a grant works only when the feature's dependencies are entitled
        $this->assertTrue(FeatureCatalog::isPlanSelectable('table_ordering'), 'precondition: released by Phase 2 (configurable, selectable, implemented)');
        $this->assertFalse($this->e($b, 'table_ordering')->allowed());

        $grant = $this->grant($b, 'table_ordering');

        $e = $this->e($b, 'table_ordering');
        $this->assertSame([Entitlement::ADMIN_GRANTED, Entitlement::SOURCE_ADMIN_GRANT], [$e->state, $e->source]);
        $this->assertSame($grant->expires_at->toIso8601String(), $e->endsAt);
        $this->assertTrue($b->fresh()->hasFeature('table_ordering'));
        $this->travelTo(CarbonImmutable::now()->addDays(31));
        $this->assertFalse($this->e($b, 'table_ordering')->allowed(), 'expired grants are inert');
    }

    /** The grantability rule stated once from the catalog: implemented AND plan-selectable AND not opt-in. Every catalog feature must obey it. */
    public function test_grantability_follows_the_catalog_contract_for_every_feature(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        foreach (FeatureCatalog::keys() as $feature) {
            $mustBeGrantable = FeatureCatalog::isImplemented($feature) && FeatureCatalog::isPlanSelectable($feature) && FeatureCatalog::featureClass($feature) !== FeatureCatalog::CLASS_OPT_IN;
            try {
                app(FeatureGrantService::class)->grant($b, $feature, 'contract sweep', CarbonImmutable::now()->addDays(5), $this->actor());
                $granted = true;
            } catch (SubscriptionException $e) {
                $this->assertSame('FEATURE_NOT_GRANTABLE', $e->errorCode, $feature);
                $granted = false;
            }
            $this->assertSame($mustBeGrantable, $granted, "{$feature}: grantable exactly when implemented, plan-selectable and not opt-in");
        }
    }

    public function test_reason_and_future_expiry_are_required_and_a_live_grant_is_not_duplicated(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $service = app(FeatureGrantService::class);
        foreach ([['  ', CarbonImmutable::now()->addDay(), 'REASON_REQUIRED'], ['ok', CarbonImmutable::now(), 'GRANT_EXPIRY_INVALID'], ['ok', CarbonImmutable::now()->subDay(), 'GRANT_EXPIRY_INVALID']] as [$reason, $expires, $code]) {
            try {
                $service->grant($b, 'analytics', $reason, $expires, $this->actor());
                $this->fail($code);
            } catch (SubscriptionException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->grant($b, 'analytics');
        $this->expectException(SubscriptionException::class);
        $this->grant($b, 'analytics');
    }

    public function test_only_monthly_restaurants_can_be_granted_to(): void
    {
        $payg = $this->restaurant('payg');
        $this->expectException(SubscriptionException::class);
        $this->grant($payg, 'analytics');
    }

    // --- SuperAdmin endpoints ----------------------------------------------------------------------------------------------------

    public function test_post_creates_an_audited_grant_and_delete_revokes_it(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $admin = $this->superAdmin();
        $url = "/api/v1/superadmin/subscription-billing/businesses/{$b->id}/feature-grants";

        $created = $this->actingAs($admin)->postJson($url, ['feature_key' => 'analytics', 'reason' => 'pilot customer', 'expires_at' => now()->addDays(10)->toIso8601String()])->assertCreated();
        $grantId = $created->json('data.id');
        $created->assertJsonPath('data.feature_key', 'analytics')->assertJsonPath('data.active', true);
        $this->assertTrue($this->e($b, 'analytics')->allowed());
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'feature_grant.created')->where('actor_id', $admin->id)->where('reason', 'pilot customer')->exists());
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($admin)->deleteJson("{$url}/{$grantId}", ['reason' => 'pilot over'])->assertOk()->assertJsonPath('data.active', false);
        $this->assertFalse($this->e($b, 'analytics')->allowed());
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'feature_grant.revoked')->where('reason', 'pilot over')->exists());
    }

    public function test_delete_on_the_collection_path_revokes_by_feature_key(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $this->grant($b, 'analytics');
        $this->actingAs($this->superAdmin())->deleteJson("/api/v1/superadmin/subscription-billing/businesses/{$b->id}/feature-grants", ['feature_key' => 'analytics', 'reason' => 'done'])->assertOk();
        $this->assertFalse($this->e($b, 'analytics')->allowed());
    }

    public function test_validation_and_error_codes(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $url = "/api/v1/superadmin/subscription-billing/businesses/{$b->id}/feature-grants";
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson($url, ['feature_key' => 'analytics', 'expires_at' => now()->addDay()->toIso8601String()])->assertStatus(422);               // reason missing
        $this->actingAs($admin)->postJson($url, ['feature_key' => 'analytics', 'reason' => 'okay pilot'])->assertStatus(422);                                                      // expiry missing
        $this->actingAs($admin)->postJson($url, ['feature_key' => 'baileys_gateway', 'reason' => 'okay pilot', 'expires_at' => now()->addDay()->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'FEATURE_NOT_GRANTABLE');
        $this->actingAs($admin)->postJson("/api/v1/superadmin/subscription-billing/businesses/".\Illuminate\Support\Str::uuid()."/feature-grants", ['feature_key' => 'analytics', 'reason' => 'okay pilot', 'expires_at' => now()->addDay()->toIso8601String()])->assertNotFound();
        $this->actingAs($admin)->deleteJson($url, ['reason' => 'nothing'])->assertNotFound();                                                                                     // nothing named
    }

    public function test_the_endpoints_are_superadmin_only_and_refused_while_servicing_is_off(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $url = "/api/v1/superadmin/subscription-billing/businesses/{$b->id}/feature-grants";
        $body = ['feature_key' => 'analytics', 'reason' => 'okay pilot', 'expires_at' => now()->addDay()->toIso8601String()];

        $this->postJson($url, $body)->assertUnauthorized();
        $owner = $this->ownerOf($b);
        $this->actingAs($owner)->postJson($url, $body)->assertForbidden();

        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->actingAs($this->superAdmin())->postJson($url, $body)->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->actingAs($this->superAdmin())->getJson($url)->assertOk();                                                                                                    // reads still work
        $this->assertSame(0, BusinessFeatureGrant::count());
    }
}
