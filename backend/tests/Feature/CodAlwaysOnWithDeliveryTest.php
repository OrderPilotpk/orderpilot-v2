<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Services\BusinessPaymentMethodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A restaurant that offers home delivery always takes cash on delivery: customers must always have a way to pay.
 * One that does not deliver is unchanged (nothing configured means no cash by default, and COD can be switched off).
 */
class CodAlwaysOnWithDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private function restaurant(array $metadata, string $slug = 'turkish-hub'): Business
    {
        $business = Business::create(['name' => 'Turkish Hub', 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true, 'metadata' => $metadata]);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);

        return $business;
    }

    private function codCodes(Business $business): array
    {
        return array_column(app(BusinessPaymentMethodService::class)->getEnabledMethods($business->fresh()), 'code');
    }

    private function api(Business $business)
    {
        return $this->actingAs($this->owner)->withHeader('X-Business-Id', $business->id);
    }

    public function test_cod_is_on_when_delivery_is_on_even_if_it_was_switched_off(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true, 'payment_settings' => ['cod_enabled' => false]]);

        $this->assertContains('cod', $this->codCodes($business));
    }

    public function test_cod_is_on_when_delivery_is_on_and_no_payment_settings_were_ever_saved(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true]);

        $this->assertContains('cod', $this->codCodes($business));
        $this->assertSame('configured', app(BusinessPaymentMethodService::class)->resolve($business)['status']);
    }

    public function test_delivery_that_was_never_switched_off_counts_as_delivery(): void
    {
        // Older restaurants have no delivery flag stored at all: delivery is on unless the owner turned it off.
        $business = $this->restaurant([]);

        $this->assertContains('cod', $this->codCodes($business));
    }

    public function test_without_home_delivery_nothing_configured_means_no_cash_and_cod_can_be_off(): void
    {
        $unconfigured = $this->restaurant(['delivery_enabled' => false], 'dine-in-only');
        $this->assertSame([], $this->codCodes($unconfigured));
        $this->assertSame('not_configured', app(BusinessPaymentMethodService::class)->resolve($unconfigured)['status']);

        $switchedOff = $this->restaurant(['delivery_enabled' => false, 'payment_settings' => ['cod_enabled' => false]], 'dine-in-off');
        $this->assertNotContains('cod', $this->codCodes($switchedOff));

        $switchedOn = $this->restaurant(['delivery_enabled' => false, 'payment_settings' => ['cod_enabled' => true]], 'dine-in-on');
        $this->assertContains('cod', $this->codCodes($switchedOn));
    }

    public function test_the_dashboard_shows_cod_on_while_delivery_is_on(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true, 'payment_settings' => ['cod_enabled' => false]]);

        $this->api($business)->getJson('/api/v1/workspace')
            ->assertOk()
            ->assertJsonPath('data.payment_settings.cod_enabled', true);
    }

    public function test_the_dashboard_shows_cod_on_for_a_restaurant_with_no_payment_settings_yet(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true]);

        $this->api($business)->getJson('/api/v1/workspace')
            ->assertOk()
            ->assertJsonPath('data.payment_settings.cod_enabled', true);
    }

    public function test_saving_payment_settings_cannot_switch_cod_off_while_delivery_is_on(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true]);

        $this->api($business)->patchJson('/api/v1/workspace', ['payment_settings' => ['cod_enabled' => false, 'default_payment_method' => 'cod']])
            ->assertOk()
            ->assertJsonPath('data.payment_settings.cod_enabled', true)
            ->assertJsonPath('data.payment_settings.default_payment_method', 'cod');

        $this->assertTrue((bool) ($business->fresh()->metadata['payment_settings']['cod_enabled'] ?? false));
    }

    public function test_cod_can_be_switched_off_together_with_home_delivery(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true]);

        $this->api($business)->patchJson('/api/v1/workspace', [
            'delivery_enabled' => false,
            'payment_settings' => ['cod_enabled' => false, 'default_payment_method' => 'cod'],
        ])
            ->assertOk()
            ->assertJsonPath('data.payment_settings.cod_enabled', false)
            ->assertJsonPath('data.payment_settings.default_payment_method', null);

        $this->assertNotContains('cod', $this->codCodes($business));
    }

    public function test_turning_delivery_back_on_brings_cod_back(): void
    {
        $business = $this->restaurant(['delivery_enabled' => false, 'payment_settings' => ['cod_enabled' => false]]);
        $this->assertNotContains('cod', $this->codCodes($business));

        $this->api($business)->patchJson('/api/v1/workspace', ['delivery_enabled' => true])->assertOk();

        $this->assertContains('cod', $this->codCodes($business));
        $this->api($business)->getJson('/api/v1/workspace')->assertJsonPath('data.payment_settings.cod_enabled', true);
    }

    public function test_a_business_that_is_not_a_restaurant_is_never_given_cash_on_delivery_by_this_rule(): void
    {
        foreach (['salon', 'clinic', 'ecommerce'] as $type) {
            $business = Business::create(['name' => ucfirst($type).' Co', 'slug' => $type.'-co', 'type' => $type, 'is_active' => true, 'metadata' => ['delivery_enabled' => true]]);

            $this->assertNotContains('cod', $this->codCodes($business), $type);
            $this->assertFalse(BusinessPaymentMethodService::codIsOn($business), $type);
        }
    }

    public function test_the_web_menu_offers_cod_to_a_delivering_restaurant(): void
    {
        $business = $this->restaurant(['delivery_enabled' => true, 'payment_settings' => ['cod_enabled' => false]]);

        $codes = collect($this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->assertOk()->json('data.restaurant.paymentMethods'))->pluck('code')->all();

        $this->assertContains('cod', $codes);
    }
}
