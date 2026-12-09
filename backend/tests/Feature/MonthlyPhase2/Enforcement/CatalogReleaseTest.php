<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The release rule (spec §7.2): a feature is plan_selectable only once its gates and tests exist. This list is the contract: adding a
 * key here without a matching Enforcement test class is a review failure.
 */
class CatalogReleaseTest extends TestCase
{
    public function test_exactly_the_enforced_features_are_selectable(): void
    {
        $expected = ['ai_bot', 'analytics', 'knowledge_faqs', 'menu_flyer_processing', 'order_placement', 'table_ordering', 'web_ordering'];
        $actual = FeatureCatalog::selectableKeys();
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    public function test_voice_ordering_is_included_but_never_a_choice_because_the_agent_does_not_transcribe(): void
    {
        $this->assertSame(FeatureCatalog::CLASS_INCLUDED, FeatureCatalog::featureClass('voice_ordering'));
        $this->assertFalse(FeatureCatalog::isPlanSelectable('voice_ordering'));
        $this->assertTrue(FeatureCatalog::isAlwaysIncluded('voice_ordering'));
        $this->assertStringContainsString('does not transcribe', FeatureCatalog::FEATURES['voice_ordering']['description']);
    }

    public function test_mandatory_opt_in_and_unavailable_features_are_never_selectable(): void
    {
        foreach (['catalog_sync', 'whatsapp_gateway', 'meta_cloud_api', 'baileys_gateway', 'broadcast'] as $key) {
            $this->assertFalse(FeatureCatalog::isPlanSelectable($key), $key);
        }
    }
}
