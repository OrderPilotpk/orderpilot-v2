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
        $expected = ['ai_bot', 'analytics', 'knowledge_faqs', 'menu_flyer_processing', 'menu_image_import', 'meta_cloud_api', 'order_placement', 'public_storefront', 'table_ordering', 'web_ordering', 'website_customization', 'whatsapp_gateway'];
        $actual = FeatureCatalog::selectableKeys();
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    public function test_table_ordering_is_selectable_only_because_its_frontend_lock_exists_and_is_tested(): void
    {
        $this->assertTrue(FeatureCatalog::isPlanSelectable('table_ordering'));
        $root = dirname(__DIR__, 5).'/frontend/src';
        $this->assertFileExists($root.'/__tests__/tableOrderingEntitlementLock.test.tsx', 'the lock tests must exist before table_ordering is selectable');
        $this->assertStringContainsString('tableOrderingLock(', (string) file_get_contents($root.'/features/tables/TableOrderingPage.tsx'), 'the Table & QR page must honour the refusal');
        $this->assertStringContainsString('tableOrderingLock(', (string) file_get_contents($root.'/features/dashboard/useGoLive.ts'), 'the get-live checklist must not offer a QR step to a refused account');
    }

    public function test_only_advertisable_features_can_be_named_to_customers(): void
    {
        $this->assertFalse(FeatureCatalog::isAdvertisable('voice_ordering'));
        $this->assertFalse(FeatureCatalog::isAdvertisable('broadcast'));
        $this->assertFalse(FeatureCatalog::isAdvertisable('baileys_gateway'));
        $this->assertTrue(FeatureCatalog::isAdvertisable('table_ordering'));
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
        foreach (['catalog_sync', 'baileys_gateway', 'broadcast'] as $key) {
            $this->assertFalse(FeatureCatalog::isPlanSelectable($key), $key);
        }
    }
}
