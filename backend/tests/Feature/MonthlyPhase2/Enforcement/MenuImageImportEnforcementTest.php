<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\Restaurant\MenuImageImport\MenuImageExtractor;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MenuImageImportTest;
use Tests\Support\FakeMenuBedrock;
use Tests\TestCase;

/**
 * menu_image_import (plan-selectable, add-on candidate, depends on the menu): who may start an AI menu read.
 *   monthly with a plan   only when the pinned plan version lists it (existing plan versions do not: they stay off)
 *   monthly, no plan yet  the compatibility answer: open
 *   PAYG                  open (an add-on candidate resolves as core until an add-on SKU for it is on sale), unless switched off
 *   legacy weekly         the weekly plan decides: 'Business' has every feature, 'Starter' / 'Pro' do not list it
 *   SuperAdmin            always let through, as for every premium route
 */
class MenuImageImportEnforcementTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        $bedrock = new FakeMenuBedrock;
        $bedrock->chunks = ['{"c":"BBQ","n":"Tikka","p":450,"k":"h"}'];
        $this->app->instance(MenuImageExtractor::class, new MenuImageExtractor($bedrock));
    }

    private function start(Business $business, ?User $user = null)
    {
        if ($user === null) {
            $user = User::factory()->create(['email_verified_at' => now()]);
            BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);
        }

        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/restaurant/menu-image-imports', ['images' => [MenuImageImportTest::png(seed: random_int(1, 250))]], ['Accept' => 'application/json']);
    }

    public function test_the_catalog_entry(): void
    {
        $this->assertTrue(FeatureCatalog::isPlanSelectable('menu_image_import'));
        $this->assertTrue(FeatureCatalog::isAddonCandidate('menu_image_import'));
        $this->assertSame(['catalog_sync'], FeatureCatalog::dependenciesOf('menu_image_import'));
        $this->assertSame('Menu import from image', FeatureCatalog::FEATURES['menu_image_import']['name']);
    }

    public function test_monthly_plans_decide(): void
    {
        $this->start($this->restaurant('monthly', ['ai_bot', 'menu_flyer_processing']))->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
        $this->start($this->restaurant('monthly', ['ai_bot', 'menu_image_import']))->assertStatus(202);
    }

    public function test_a_monthly_restaurant_without_a_plan_source_keeps_the_compatibility_answer(): void
    {
        $this->start($this->restaurant('monthly', null))->assertStatus(202);
    }

    public function test_payg_is_open_unless_switched_off(): void
    {
        $open = $this->restaurant('payg');
        $this->assertTrue(app(EntitlementResolver::class)->allows($open, 'menu_image_import'));
        $this->start($open)->assertStatus(202);

        $off = $this->restaurant('payg', [], 'Business', ['feature_overrides' => ['menu_image_import' => ['enabled' => false]]]);
        $this->start($off)->assertStatus(403);
    }

    public function test_legacy_weekly_plans_decide(): void
    {
        $this->start($this->restaurant('legacy', [], 'Business'))->assertStatus(202);
        $this->start($this->restaurant('legacy', [], 'Starter'))->assertStatus(403);
    }

    public function test_a_superadmin_is_let_through_and_the_job_honours_it(): void
    {
        $business = $this->restaurant('monthly', ['ai_bot']);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);

        $this->start($business, $admin)->assertStatus(202)->assertJsonPath('data.status', 'done');
    }
}
