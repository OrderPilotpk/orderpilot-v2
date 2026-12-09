<?php

namespace Tests\Feature\MonthlyPhase2;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The catalog tells the Plan Builder WHY a feature cannot be chosen, and which features may be named to customers. Voice ordering and
 * every other unavailable functionality is never advertised: not in the builder preview data, not in the public plans API.
 */
class PlanCatalogReasonsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/superadmin/commercial-billing';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    /** @return array<string, array<string, mixed>> */
    private function catalog(): array
    {
        $features = $this->actingAs($this->admin)->getJson(self::BASE.'/plan-catalog')->assertOk()->json('data.features');

        return array_column($features, null, 'key');
    }

    public function test_every_feature_that_cannot_be_chosen_carries_a_reason_and_a_choice_carries_none(): void
    {
        foreach ($this->catalog() as $key => $f) {
            if ($f['plan_selectable'] || $f['class'] === FeatureCatalog::CLASS_MANDATORY) {
                $this->assertNull($f['unavailable_reason'], "{$key} is a choice or mandatory: no blocker");

                continue;
            }
            $this->assertIsArray($f['unavailable_reason'], "{$key} cannot be chosen so it must say why");
            $this->assertNotSame('', trim($f['unavailable_reason']['message']));
        }
    }

    public function test_reason_codes_follow_the_catalog_class(): void
    {
        $c = $this->catalog();
        $this->assertSame('opt_in', $c['baileys_gateway']['unavailable_reason']['code']);
        $this->assertSame('unavailable', $c['broadcast']['unavailable_reason']['code']);
        $this->assertSame('not_offered', $c['voice_ordering']['unavailable_reason']['code']);
    }

    public function test_only_implemented_mandatory_and_configurable_features_are_advertised(): void
    {
        foreach ($this->catalog() as $key => $f) {
            $expected = FeatureCatalog::isImplemented($key) && in_array($f['class'], [FeatureCatalog::CLASS_MANDATORY, FeatureCatalog::CLASS_CONFIGURABLE], true);
            $this->assertSame($expected, $f['advertised'], $key);
        }
        $c = $this->catalog();
        $this->assertFalse($c['voice_ordering']['advertised']);
        $this->assertFalse($c['broadcast']['advertised']);
        $this->assertFalse($c['baileys_gateway']['advertised']);
    }

    public function test_voice_ordering_and_unavailable_features_are_never_in_the_public_plans_api(): void
    {
        $slug = 'no-voice';
        $created = $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans', [
            'slug' => $slug, 'internal_name' => 'No voice', 'visibility' => 'public', 'display_order' => 1,
            'draft' => ['name' => 'Everything', 'description' => 'd', 'price_minor' => 500000, 'features' => FeatureCatalog::selectableKeys(), 'limits' => []],
        ])->assertCreated();
        $plan = $created->json('data');
        $this->actingAs($this->admin)->postJson(self::BASE."/subscription-plans/{$plan['id']}/publish", ['version_id' => $plan['draft_version']['id'], 'reason' => 'launch'])->assertOk();

        $body = $this->getJson('/api/v1/public/subscription-plans')->assertOk()->getContent();
        foreach (['voice_ordering', 'Voice-note', 'voice note', 'broadcast', 'baileys_gateway'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $body, "{$needle} must never be advertised");
        }
    }

    public function test_the_builder_catalog_does_not_describe_voice_ordering_as_a_working_feature(): void
    {
        $voice = $this->catalog()['voice_ordering'];
        $this->assertStringNotContainsString('Customers order with WhatsApp voice notes', $voice['description']);
        $this->assertStringContainsString('never advertised', $voice['description']);
    }
}
