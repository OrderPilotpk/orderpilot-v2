<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Domain\CommercialBilling\Entitlements\EnforcementGate;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression matrix: the Phase 2 enforcement gate must leave PAYG and legacy weekly restaurants exactly as they were, for every
 * feature that has an enforcement point, with and without an administrative override. Only a monthly restaurant is narrowed by its plan.
 *
 * An explicit `enabled:false` override did NOT reach the newly gated surfaces before Phase 2; now it does for EVERY cohort (listed in
 * docs/billing/PHASE2_OVERRIDE_IMPACT.md). That is the one intended behaviour change for PAYG/legacy. Everything else (a legacy plan that
 * never included the feature, an `enabled:true` override) is unchanged.
 */
class PaygLegacyRegressionMatrixTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private const GATED = ['web_ordering', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing', 'analytics', 'table_ordering'];

    private function gate(): EnforcementGate
    {
        return app(EnforcementGate::class);
    }

    private function open(string $cohort, string $feature, array $meta = [], string $legacyPlan = 'Business'): bool
    {
        $business = $this->restaurant($cohort, [], $legacyPlan, $meta);   // build first: the monthly cohort rebinds the plan source

        return $this->gate()->allows($business, $feature);
    }

    public function test_payg_and_legacy_keep_every_gated_surface_open_with_no_override(): void
    {
        foreach (['payg', 'legacy'] as $cohort) {
            foreach (self::GATED as $feature) {
                $this->assertTrue($this->open($cohort, $feature), "{$cohort} / {$feature} stays open");
            }
        }
    }

    public function test_a_legacy_weekly_plan_that_never_included_a_feature_is_not_newly_refused(): void
    {
        foreach (['analytics', 'menu_flyer_processing', 'knowledge_faqs'] as $feature) {
            $this->assertTrue($this->open('legacy', $feature, [], 'Starter'), "legacy Starter / {$feature}");
        }
    }

    public function test_an_enabled_true_override_changes_nothing_for_payg_and_legacy(): void
    {
        foreach (['payg', 'legacy'] as $cohort) {
            foreach (self::GATED as $feature) {
                $meta = ['feature_overrides' => [$feature => ['enabled' => true, 'reason' => 'granted']]];
                $this->assertTrue($this->open($cohort, $feature, $meta), "{$cohort} / {$feature} enabled:true");
            }
        }
    }

    public function test_an_explicit_switch_off_now_restricts_every_cohort_on_every_newly_gated_surface(): void
    {
        foreach (['payg', 'legacy', 'monthly'] as $cohort) {
            foreach (['web_ordering', 'knowledge_faqs', 'menu_flyer_processing', 'analytics'] as $feature) {
                $meta = ['feature_overrides' => [$feature => ['enabled' => false, 'reason' => 'ops']]];
                $business = $this->restaurant($cohort, ['web_ordering', 'ai_bot', 'knowledge_faqs', 'menu_flyer_processing', 'analytics'], 'Business', $meta);
                $this->assertFalse($this->gate()->allows($business, $feature), "{$cohort} / {$feature} switched off");
            }
        }
    }

    public function test_a_switch_off_of_one_feature_never_restricts_another(): void
    {
        foreach (['payg', 'legacy'] as $cohort) {
            $meta = ['feature_overrides' => ['analytics' => ['enabled' => false, 'reason' => 'ops']]];
            $business = $this->restaurant($cohort, [], 'Business', $meta);
            foreach (array_diff(self::GATED, ['analytics']) as $feature) {
                $this->assertTrue($this->gate()->allows($business, $feature), "{$cohort} / {$feature} unaffected by an analytics switch-off");
            }
        }
    }

    public function test_only_a_monthly_restaurant_is_narrowed_by_its_plan(): void
    {
        foreach (self::GATED as $feature) {
            $without = $this->restaurant('monthly', []);
            $this->assertFalse($this->gate()->allows($without, $feature), "monthly without the plan feature / {$feature}");
            if (FeatureCatalog::isPlanSelectable($feature)) {
                $with = $this->restaurant('monthly', [$feature]);
                $this->assertTrue($this->gate()->allows($with, $feature), "monthly with the plan feature / {$feature}");
            }
        }
    }

    public function test_the_audit_command_names_exactly_the_features_that_gained_a_gate(): void
    {
        $this->assertEqualsCanonicalizing(
            ["web_ordering", "menu_flyer_processing", "knowledge_faqs", "order_placement", "table_ordering"],
            array_keys(\App\Console\Commands\AuditFeatureOverridesCommand::NEWLY_ENFORCED),
        );
    }
}
