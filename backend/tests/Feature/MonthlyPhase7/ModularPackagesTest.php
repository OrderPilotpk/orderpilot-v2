<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Plans\PlanException;
use App\Domain\CommercialBilling\Plans\PlanValidator;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase2\Enforcement\EnforcementFixtures;
use Tests\TestCase;

/**
 * Phase 7: the modules (WhatsApp AI, Table QR, public page, web ordering, website customization) as independent, dependency-checked plan
 * choices. Three package shapes plus a custom one, enforced on the real API, the public page and the resolver, with PAYG untouched.
 */
class ModularPackagesTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private const WHATSAPP_ONLY = ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing'];

    private const QR_WEB = ['public_storefront', 'web_ordering', 'table_ordering', 'website_customization'];

    private const PREMIUM = ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing', 'analytics', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization'];

    private const CUSTOM = ['public_storefront', 'website_customization'];   // a branded menu page, no ordering of any kind

    /** @return array<string, list<string>> */
    private function allowedModules(Business $b): array
    {
        $resolver = app(EntitlementResolver::class);
        $keys = ['ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing', 'analytics', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization', 'catalog_sync', 'whatsapp_gateway', 'meta_cloud_api'];

        return ['on' => array_values(array_filter($keys, fn ($k) => $resolver->allows($b, $k))), 'off' => array_values(array_filter($keys, fn ($k) => ! $resolver->allows($b, $k)))];
    }

    public function test_the_four_package_shapes_open_exactly_their_modules(): void
    {
        $everything = ['ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing', 'analytics', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization', 'whatsapp_gateway', 'meta_cloud_api'];
        $whatsapp = ['whatsapp_gateway', 'meta_cloud_api', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing'];
        $page = ['public_storefront', 'web_ordering', 'table_ordering', 'website_customization'];

        // WhatsApp only: the connection, inbox, AI, ordering, knowledge and flyers; no public page of any kind. The menu is always there.
        $wa = $this->allowedModules($this->restaurant('monthly', self::WHATSAPP_ONLY));
        $this->assertEqualsCanonicalizing([...$whatsapp, 'catalog_sync'], $wa['on']);
        $this->assertEqualsCanonicalizing(['analytics', ...$page], $wa['off']);

        // QR + Web with NO WhatsApp at all: no connection, no inbox, no AI.
        $qr = $this->allowedModules($this->restaurant('monthly', self::QR_WEB));
        $this->assertEqualsCanonicalizing([...$page, 'catalog_sync'], $qr['on']);
        $this->assertEqualsCanonicalizing(['analytics', ...$whatsapp], $qr['off']);

        // Premium: everything.
        $premium = $this->allowedModules($this->restaurant('monthly', self::PREMIUM));
        $this->assertSame([], $premium['off']);
        $this->assertEqualsCanonicalizing([...$everything, 'catalog_sync'], $premium['on']);

        // Branded menu only: the page and its look, no ordering of any kind, no WhatsApp.
        $custom = $this->allowedModules($this->restaurant('monthly', self::CUSTOM));
        $this->assertEqualsCanonicalizing(['public_storefront', 'website_customization', 'catalog_sync'], $custom['on']);
        $this->assertContains('web_ordering', $custom['off']);
        $this->assertContains('whatsapp_gateway', $custom['off']);
    }

    public function test_the_whatsapp_foundation_carries_everything_that_runs_on_it(): void
    {
        // A plan that lists the AI but not the connection or inbox gets no AI (and a plan version published before they were choices keeps them).
        $b = $this->restaurant('monthly', ['ai_bot']);
        $resolver = app(EntitlementResolver::class);
        $this->assertTrue($resolver->allows($b, 'meta_cloud_api') && $resolver->allows($b, 'whatsapp_gateway'), 'implied for a version that lists any WhatsApp feature');

        // OrderPilot switching the connection off takes the AI and the inbox with it, in a plan that lists them.
        $b = $this->restaurant('monthly', self::WHATSAPP_ONLY);
        $b->forceFill(['metadata' => array_merge($b->metadata ?? [], ['feature_overrides' => ['meta_cloud_api' => ['enabled' => false, 'reason' => 'test']]])])->save();
        $resolver = app(EntitlementResolver::class);
        $this->assertFalse($resolver->allows($b->fresh(), 'meta_cloud_api'));
        $this->assertFalse($resolver->allows($b->fresh(), 'whatsapp_gateway'));
        $this->assertFalse($resolver->allows($b->fresh(), 'ai_bot'));
        $this->assertSame('FEATURE_DEPENDENCY_UNMET', $resolver->resolve($b->fresh(), 'ai_bot')->reasonCode);
    }

    public function test_a_whatsapp_free_plan_refuses_inbox_actions_and_keeps_history_readable(): void
    {
        $qr = $this->restaurant('monthly', self::QR_WEB);
        $u = $this->owner($qr);
        $this->asOwner($u, $qr, 'GET', 'conversations')->assertOk();   // stored conversations stay readable
        $this->asOwner($u, $qr, 'POST', 'conversations/'.\Illuminate\Support\Str::uuid().'/messages', ['body' => 'hi'])->assertStatus(403)->assertJsonPath('error.details.cause', 'not_in_plan')->assertJsonPath('error.details.feature', 'whatsapp_gateway');
        $this->asOwner($u, $qr, 'POST', 'conversations/'.\Illuminate\Support\Str::uuid().'/takeover')->assertStatus(403);
        $this->asOwner($u, $qr, 'POST', 'conversations/'.\Illuminate\Support\Str::uuid().'/resume-ai')->assertStatus(403);
        $this->asOwner($u, $qr, 'POST', 'whatsapp/meta-connect', ['access_token' => 'x', 'phone_number_id' => '1', 'waba_id' => '1'])->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_DISABLED');   // no connection either
        $this->asOwner($u, $qr, 'GET', 'whatsapp/connection')->assertOk();   // the stored connection state stays readable

        \Tests\Support\FakePlanEntitlementSource::bind(self::WHATSAPP_ONLY);
        $wa = $this->restaurant('monthly', self::WHATSAPP_ONLY);
        $this->asOwner($this->owner($wa), $wa, 'POST', 'conversations/'.\Illuminate\Support\Str::uuid().'/takeover')->assertStatus(404);   // allowed through; this conversation simply does not exist
    }

    public function test_a_plan_published_before_the_public_page_became_a_module_keeps_its_page(): void
    {
        // Plan versions are immutable: a version that lists web ordering or Table QR only still has the page it always had.
        foreach ([['web_ordering', true], ['table_ordering', true], ['website_customization', false]] as [$listed, $pageOpen]) {
            $b = $this->restaurant('monthly', [$listed]);   // binds the plan source; the resolver is fetched after it
            $this->assertSame($pageOpen, app(EntitlementResolver::class)->allows($b, 'public_storefront'), $listed);
        }
    }

    public function test_the_plan_builder_enforces_the_module_dependencies(): void
    {
        $validator = app(PlanValidator::class);
        $make = fn (array $f) => new SubscriptionPlanVersion(['name' => 'X', 'price_minor' => 100000, 'currency' => 'PKR', 'interval' => 'month', 'features' => $f, 'limits' => []]);

        foreach ([['website_customization'], ['web_ordering'], ['table_ordering'], ['web_ordering', 'website_customization'], ['ai_bot'], ['whatsapp_gateway'], ['meta_cloud_api', 'ai_bot']] as $broken) {
            try {
                $validator->assertPublishable($make($broken));
                $this->fail('a missing dependency must be refused: '.implode(',', $broken));
            } catch (PlanException $e) {
                $this->assertSame('PLAN_FEATURE_DEPENDENCY_MISSING', $e->errorCode);
            }
        }
        foreach ([self::WHATSAPP_ONLY, self::QR_WEB, self::PREMIUM, self::CUSTOM] as $ok) {
            $validator->assertPublishable($make($ok));
        }
        $this->assertSame(['meta_cloud_api', 'whatsapp_gateway', 'catalog_sync'], FeatureCatalog::dependenciesOf('ai_bot'));
        $this->assertSame(['meta_cloud_api'], FeatureCatalog::dependenciesOf('whatsapp_gateway'));
        $this->assertSame(['public_storefront'], FeatureCatalog::dependenciesOf('web_ordering'));
        $this->assertSame(['public_storefront'], FeatureCatalog::dependenciesOf('website_customization'));
    }

    /** @return array<string, mixed> a complete, valid website-settings body */
    private function look(): array
    {
        return ['accent' => '#112233', 'headingFont' => 'poppins', 'bodyFont' => 'dm-sans', 'banners' => [], 'announcement' => ['enabled' => false, 'text' => '']];
    }

    private function owner(Business $b): User
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $u->id, 'role' => 'owner', 'is_active' => true]);

        return $u;
    }

    private function asOwner(User $u, Business $b, string $method, string $uri, array $body = [])
    {
        return $this->actingAs($u)->withHeaders(['X-Business-Id' => $b->id])->json($method, '/api/v1/'.$uri, $body);
    }

    public function test_website_customization_is_enforced_on_every_change_but_saved_values_and_reads_survive(): void
    {
        $wa = $this->restaurant('monthly', self::WHATSAPP_ONLY);
        $u = $this->owner($wa);

        $this->asOwner($u, $wa, 'GET', 'website-settings')->assertOk();   // reading is shared history, never locked
        $r = $this->asOwner($u, $wa, 'PUT', 'website-settings', $this->look())->assertStatus(403);
        $r->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED')->assertJsonPath('error.details.cause', 'not_in_plan')->assertJsonPath('error.details.feature', 'website_customization');
        $this->asOwner($u, $wa, 'POST', 'website-settings/banners')->assertStatus(403);
        $this->asOwner($u, $wa, 'DELETE', 'website-settings/banners/'.\Illuminate\Support\Str::uuid())->assertStatus(403);

        $qr = $this->restaurant('monthly', self::QR_WEB);   // rebinds the plan source
        $this->asOwner($this->owner($qr), $qr, 'PUT', 'website-settings', $this->look())->assertOk();
    }

    public function test_saved_customization_is_kept_but_not_shown_while_the_module_is_off_and_returns_with_it(): void
    {
        $b = $this->restaurant('monthly', self::QR_WEB);
        $this->asOwner($this->owner($b), $b, 'PUT', 'website-settings', $this->look())->assertOk();
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()->assertJsonPath('data.theme.accent', '#112233');

        \Tests\Support\FakePlanEntitlementSource::bind(['public_storefront', 'web_ordering']);   // the plan loses the module
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()->assertJsonPath('data.theme.accent', '#15803d');

        \Tests\Support\FakePlanEntitlementSource::bind(self::QR_WEB);
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()->assertJsonPath('data.theme.accent', '#112233');
    }

    public function test_a_plan_without_the_public_page_has_no_public_page_and_no_qr_settings_changes(): void
    {
        $wa = $this->restaurant('monthly', self::WHATSAPP_ONLY);
        $this->getJson("/api/v1/storefront/{$wa->slug}/menu")->assertStatus(404);   // same answer as an unknown restaurant

        $u = $this->owner($wa);
        $this->asOwner($u, $wa, 'GET', 'table-ordering/settings')->assertOk();   // the stored tables remain readable
        $this->asOwner($u, $wa, 'PUT', 'table-ordering/settings', ['enabled' => true, 'tables' => ['1']])->assertStatus(403);   // refused by the table-ordering availability rules (own error code)
        $this->asOwner($u, $wa, 'POST', 'table-ordering/tables/1/rotate-token')->assertStatus(403);

        $qr = $this->restaurant('monthly', self::QR_WEB);   // (rebinds the plan source: bind again for the WhatsApp-only one below)
        $this->getJson("/api/v1/storefront/{$qr->slug}/menu")->assertOk()->assertJsonPath('data.restaurant.onlineOrdering.web', true);
        $this->webOrder($qr)->assertStatus(201);
        $this->qrOrder($qr)->assertStatus(201);

        \Tests\Support\FakePlanEntitlementSource::bind(self::WHATSAPP_ONLY);
        $this->webOrder($wa)->assertStatus(403);   // and no web or QR order can sneak in either
    }

    public function test_the_four_causes_are_told_apart(): void
    {
        $b = $this->restaurant('monthly', self::WHATSAPP_ONLY);
        $policy = app(BusinessAccessPolicy::class);

        $this->assertSame('not_in_plan', $policy->denialCause($b, 'website_customization'));
        $this->assertNull($policy->denialCause($b, 'ai_bot'));
        $this->assertSame('unavailable', $policy->denialCause($b, 'broadcast'));
        $b->forceFill(['metadata' => array_merge($b->metadata ?? [], ['feature_overrides' => ['ai_bot' => ['enabled' => false, 'reason' => 'test']]])])->save();
        $this->assertSame('admin_restricted', $policy->denialCause($b->fresh(), 'ai_bot'));
        $b->forceFill(['is_active' => false])->save();
        $this->assertSame('admin_restricted', $policy->denialCause($b->fresh(), 'website_customization'));
    }

    public function test_payg_and_legacy_restaurants_keep_every_module(): void
    {
        \Tests\Support\FakePlanEntitlementSource::bind([]);   // whatever a plan source says, they never consult it
        foreach (['payg', 'legacy'] as $cohort) {
            $b = $this->restaurant($cohort);
            $m = $this->allowedModules($b);
            foreach (['public_storefront', 'website_customization', 'web_ordering', 'table_ordering'] as $feature) {
                $this->assertContains($feature, $m['on'], "$cohort keeps $feature");
            }
            $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk();
            $u = $this->owner($b);
            $this->asOwner($u, $b, 'PUT', 'website-settings', $this->look())->assertOk();
        }
    }
}
