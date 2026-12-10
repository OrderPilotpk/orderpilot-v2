<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Domain\Agent\Restaurant\MenuDeliveryService;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuFlyer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakePlanEntitlementSource;
use Tests\TestCase;

/** menu_flyer_processing, analytics and ai_bot: monthly-denied, monthly-allowed, PAYG unchanged, legacy unchanged. */
class FlyerAnalyticsAiEnforcementTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private function owner(Business $b): \Illuminate\Testing\TestResponse|self
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        return $this->actingAs($user)->withHeader('X-Business-Id', $b->id);
    }

    private function upload(Business $b)
    {
        Storage::fake('public');

        return $this->owner($b)->postJson('/api/v1/restaurant/menu-flyers', ['file' => UploadedFile::fake()->create('menu.jpg', 100, 'image/jpeg')]);
    }

    private function usableFlyer(Business $b): MenuFlyer
    {
        Storage::fake('public');

        return app(MenuFlyerService::class)->storeFlyer(UploadedFile::fake()->create('menu.jpg', 100, 'image/jpeg'), $b->id, 'public');
    }

    // ---- menu_flyer_processing -------------------------------------------------------------------------------------------

    public function test_monthly_plan_without_flyers_refuses_upload_with_a_stable_code(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot']);

        $this->upload($b)->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_IN_PLAN');
        $this->assertSame(0, MenuFlyer::count());
    }

    public function test_monthly_plan_with_flyers_uploads_and_the_agent_sends_the_flyer(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot', 'menu_flyer_processing']);

        $this->upload($b)->assertStatus(201);
        $this->assertSame('flyer', app(MenuDeliveryService::class)->decide($b)['format']);
    }

    public function test_without_the_feature_the_agent_falls_back_to_the_text_menu_and_the_files_are_kept(): void
    {
        $b = $this->restaurant('monthly', ['ai_bot', 'menu_flyer_processing']);
        $this->usableFlyer($b);
        FakePlanEntitlementSource::bind(['ai_bot']);

        $this->assertSame('text', app(MenuDeliveryService::class)->decide($b)['format']);
        $this->assertNull(app(MenuDeliveryService::class)->usableFlyer($b));
        $this->assertSame(1, MenuFlyer::where('business_id', $b->id)->count());
        $this->owner($b)->getJson('/api/v1/restaurant/menu-flyers')->assertOk();   // listing stays readable
    }

    public function test_payg_and_legacy_flyers_are_unchanged(): void
    {
        foreach (['payg' => 'Business', 'legacy' => 'Pro'] as $cohort => $plan) {
            $b = $this->restaurant($cohort, [], $plan);
            FakePlanEntitlementSource::bind([]);

            $this->upload($b)->assertStatus(201);
            $this->assertSame('flyer', app(MenuDeliveryService::class)->decide($b)['format'], $cohort);
        }
    }

    public function test_a_legacy_plan_that_never_had_flyers_is_not_newly_blocked_by_the_new_gate(): void
    {
        // Starter has no menu_flyer_processing in legacyPlanHasFeature(); flyers were never route-gated, so the upload keeps working.
        $b = $this->restaurant('legacy', [], 'Starter');

        $this->assertFalse($b->hasFeature('menu_flyer_processing'));
        $this->upload($b)->assertStatus(201);
    }

    // ---- analytics --------------------------------------------------------------------------------------------------------

    public function test_analytics_overview_is_refused_for_monthly_without_it_and_open_with_it(): void
    {
        $denied = $this->restaurant('monthly', ['ai_bot']);
        $this->owner($denied)->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
        $this->owner($denied)->getJson('/api/v1/restaurant/analytics')->assertStatus(403);

        $allowed = $this->restaurant('monthly', ['ai_bot', 'analytics']);
        $this->owner($allowed)->getJson('/api/v1/analytics/overview')->assertOk();
    }

    public function test_analytics_is_unchanged_for_payg_and_legacy(): void
    {
        $payg = $this->restaurant('payg');
        FakePlanEntitlementSource::bind([]);
        $this->owner($payg)->getJson('/api/v1/analytics/overview')->assertOk();

        $legacy = $this->restaurant('legacy', [], 'Pro');
        $this->owner($legacy)->getJson('/api/v1/analytics/overview')->assertOk();

        $starter = $this->restaurant('legacy', [], 'Starter');
        $this->owner($starter)->getJson('/api/v1/analytics/overview')->assertStatus(403);   // exactly as before: Starter never had analytics
    }

    public function test_operational_order_data_stays_readable_without_analytics(): void
    {
        $b = $this->restaurant('monthly', ['web_ordering']);
        $this->webOrder($b)->assertStatus(201);
        FakePlanEntitlementSource::bind([]);

        $api = $this->owner($b);
        $api->getJson('/api/v1/restaurant/orders')->assertOk();
        $api->getJson('/api/v1/customers')->assertOk();
    }

    // ---- ai_bot ---------------------------------------------------------------------------------------------------------

    public function test_ai_bot_follows_the_resolver_for_monthly_and_is_unchanged_elsewhere(): void
    {
        $in = $this->restaurant('monthly', ['ai_bot']);
        $this->assertTrue($in->isAiEnabled());

        $out = $this->restaurant('monthly', ['web_ordering']);
        $this->assertFalse($out->isAiEnabled());

        $payg = $this->restaurant('payg');
        FakePlanEntitlementSource::bind([]);
        $this->assertTrue($payg->fresh()->isAiEnabled());

        $legacy = $this->restaurant('legacy', [], 'Business');
        $this->assertTrue($legacy->fresh()->isAiEnabled());
    }
}
