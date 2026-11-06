<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * When a restaurant's free trial has ended, its web menu and table QR ordering stop, with a clear answer and the
 * OrderPilot contact so the owner can activate a plan.
 */
class StorefrontTrialExpiredTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.support.whatsapp' => null]);
        $this->business = Business::create(['name' => 'Turkish Hub', 'slug' => 'turkish-hub', 'type' => 'restaurant', 'is_active' => true]);
        $this->business->forceFill(['approval_status' => 'approved', 'trial_ends_at' => now()->addDays(5)])->save();
    }

    private function expire(): void
    {
        $this->business->forceFill(['trial_ends_at' => now()->subHour()])->save();
    }

    private function platformSettings(array $general): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'platform_settings'],
            ['value' => json_encode(['general' => $general]), 'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function assertTrialExpired($response): void
    {
        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'TRIAL_EXPIRED')
            ->assertJsonPath('error.details.restaurant_name', 'Turkish Hub');
    }

    public function test_the_web_menu_works_during_the_trial(): void
    {
        $this->getJson('/api/v1/storefront/turkish-hub/menu')->assertOk();
    }

    public function test_the_web_menu_stops_when_the_trial_has_ended(): void
    {
        $this->expire();

        $this->assertTrialExpired($this->getJson('/api/v1/storefront/turkish-hub/menu'));
    }

    public function test_table_qr_ordering_stops_too(): void
    {
        $this->expire();

        $this->assertTrialExpired($this->getJson('/api/v1/storefront/turkish-hub/table/validate?table=1&table_token='.str_repeat('a', 64)));
        $this->assertTrialExpired($this->postJson('/api/v1/storefront/turkish-hub/table/session/resolve', ['table_number' => '1']));
        $this->assertTrialExpired($this->getJson('/api/v1/storefront/turkish-hub/table/session?table=1'));
        $this->assertTrialExpired($this->postJson('/api/v1/storefront/turkish-hub/table/session/requests', []));
        $this->assertTrialExpired($this->postJson('/api/v1/storefront/turkish-hub/orders', ['items' => []]));
    }

    public function test_web_orders_and_delivery_quotes_stop(): void
    {
        $this->expire();

        $this->assertTrialExpired($this->postJson('/api/v1/storefront/turkish-hub/web-orders', ['items' => []]));
        $this->assertTrialExpired($this->postJson('/api/v1/storefront/turkish-hub/delivery-quote', ['delivery_address' => 'Latifabad']));
    }

    public function test_a_paid_plan_keeps_the_web_menu_working_after_the_trial_dates_pass(): void
    {
        $this->expire();
        $plan = \App\Models\Plan::create([
            'id' => 'business-plan-test', 'name' => 'Business', 'slug' => 'business-test', 'price_monthly' => 24999.0,
            'price_yearly' => 249990.0, 'currency' => 'PKR', 'max_staff_users' => 10, 'is_active' => true, 'is_public' => true,
        ]);
        Subscription::create([
            'business_id' => $this->business->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly',
            'amount' => 24999, 'currency' => 'PKR', 'starts_at' => now()->subMonth(), 'current_period_ends_at' => now()->addMonth(),
        ]);

        $this->getJson('/api/v1/storefront/turkish-hub/menu')->assertOk();
    }

    public function test_the_message_carries_the_orderpilot_whatsapp_contact_when_one_is_set(): void
    {
        $this->expire();
        $this->platformSettings(['supportWhatsapp' => '0311 0139271', 'supportEmail' => 'help@orderpilot.pk']);

        $this->getJson('/api/v1/storefront/turkish-hub/menu')
            ->assertStatus(403)
            ->assertJsonPath('error.details.support_whatsapp', '923110139271')
            ->assertJsonPath('error.details.support_email', 'help@orderpilot.pk');
    }

    public function test_an_international_number_is_kept_and_a_missing_one_is_null(): void
    {
        $this->expire();
        $this->platformSettings(['supportWhatsapp' => '+92 (311) 013-9271']);
        $this->getJson('/api/v1/storefront/turkish-hub/menu')->assertJsonPath('error.details.support_whatsapp', '923110139271');

        $this->platformSettings(['supportWhatsapp' => '']);
        $this->getJson('/api/v1/storefront/turkish-hub/menu')->assertJsonPath('error.details.support_whatsapp', null);

        config(['services.support.whatsapp' => '03001234567']);
        $this->getJson('/api/v1/storefront/turkish-hub/menu')->assertJsonPath('error.details.support_whatsapp', '923001234567');
    }

    public function test_an_unknown_restaurant_is_still_an_ordinary_404_and_tracking_an_existing_order_is_not_blocked(): void
    {
        $this->expire();

        $this->getJson('/api/v1/storefront/nobody/menu')->assertNotFound();
        // the status page of an order already placed is a separate route and is not caught by the trial guard
        $status = $this->getJson('/api/v1/storefront/orders/00000000-0000-0000-0000-000000000000/status');
        $this->assertNotSame('TRIAL_EXPIRED', $status->json('error.code'));
    }

    public function test_a_restaurant_that_is_not_approved_yet_is_not_treated_as_expired(): void
    {
        $this->business->forceFill(['approval_status' => 'pending', 'trial_ends_at' => now()->subDay()])->save();

        $this->assertFalse($this->business->fresh()->isTrialExpired());
    }
}
