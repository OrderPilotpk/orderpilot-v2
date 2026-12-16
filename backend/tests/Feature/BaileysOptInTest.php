<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** WhatsApp Web (QR / Baileys) is opt-in: Meta is the default and only a SuperAdmin switch-on grants Baileys to a restaurant. */
class BaileysOptInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys.requires_opt_in' => true]);   // the production rule; the test environment default is off for the older messaging tests
    }

    private function business(string $slug): Business
    {
        return Business::create(['name' => "Biz {$slug}", 'slug' => $slug, 'type' => 'restaurant', 'phone' => '+923001234567', 'is_active' => true]);
    }

    private function owner(Business $business): User
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        return $user;
    }

    /** @return array<string, array{0: bool}> */
    public static function cohorts(): array
    {
        return ['prepaid (PAYG)' => [true], 'legacy weekly' => [false]];
    }

    /** @dataProvider cohorts */
    public function test_baileys_is_off_by_default_and_meta_stays_on(bool $prepaid): void
    {
        config(['commercial_billing.prepaid_enabled' => $prepaid]);
        $business = $this->business('opt-in-default-'.($prepaid ? 'p' : 'l'));

        $this->assertFalse($business->hasFeature('baileys_gateway'));
        $this->assertTrue($business->hasFeature('meta_cloud_api'));
        $this->assertTrue($business->hasFeature('whatsapp_gateway'));
        $this->assertSame(EntitlementResolver::REASON_OPT_IN, app(EntitlementResolver::class)->resolve($business, 'baileys_gateway')->reasonCode);
    }

    /** @dataProvider cohorts */
    public function test_a_superadmin_switch_on_grants_baileys_and_switch_off_or_clear_takes_it_back(bool $prepaid): void
    {
        config(['commercial_billing.prepaid_enabled' => $prepaid]);
        $business = $this->business('opt-in-switch-'.($prepaid ? 'p' : 'l'));

        $business->setFeatureOverride('baileys_gateway', true, 'Pays for the QR option');
        $this->assertTrue($business->fresh()->hasFeature('baileys_gateway'));

        $business->setFeatureOverride('baileys_gateway', false, 'Switched off');
        $this->assertFalse($business->fresh()->hasFeature('baileys_gateway'));
        $this->assertSame(Entitlement::ADMINISTRATIVELY_DENIED, app(EntitlementResolver::class)->resolve($business->fresh(), 'baileys_gateway')->state);

        $business->setFeatureOverride('baileys_gateway', null);
        $this->assertFalse($business->fresh()->hasFeature('baileys_gateway'), 'clearing the switch returns to the default: off');
    }

    public function test_the_connection_endpoint_hides_baileys_until_switched_on_and_switching_to_it_is_refused(): void
    {
        $business = $this->business('opt-in-api');
        $owner = $this->owner($business);
        $headers = ['X-Business-Id' => $business->id];

        $this->actingAs($owner)->withHeaders($headers)->postJson('/api/v1/whatsapp/switch-baileys')->assertStatus(403);
        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/v1/whatsapp/connection')
            ->assertOk()->assertJsonPath('data.features.baileys_gateway', false)->assertJsonPath('data.features.meta_cloud_api', true);

        $business->setFeatureOverride('baileys_gateway', true, 'enabled');
        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/v1/whatsapp/connection')
            ->assertOk()->assertJsonPath('data.features.baileys_gateway', true);
    }

    public function test_the_migration_grandfathers_restaurants_that_already_used_baileys_and_nobody_else(): void
    {
        $used = $this->business('grand-used');
        $never = $this->business('grand-never');
        $meta = $this->business('grand-meta');
        $off = $this->business('grand-off');
        WhatsAppConnection::create(['business_id' => $used->id, 'transport' => 'baileys', 'status' => 'disconnected', 'last_connected_at' => now()->subDays(3)]);
        WhatsAppConnection::create(['business_id' => $never->id, 'transport' => 'baileys', 'status' => 'disconnected']);
        WhatsAppConnection::create(['business_id' => $meta->id, 'transport' => 'meta_cloud', 'status' => 'connected', 'connected_at' => now()->subDay()]);
        WhatsAppConnection::create(['business_id' => $off->id, 'transport' => 'baileys', 'status' => 'connected', 'connected_at' => now()->subDay()]);
        $off->setFeatureOverride('baileys_gateway', false, 'A SuperAdmin switched it off');

        $migration = require database_path('migrations/2026_12_05_000001_grandfather_baileys_connections.php');
        $migration->up();
        $migration->up();   // idempotent

        $this->assertTrue($used->fresh()->hasFeature('baileys_gateway'));
        $this->assertFalse($never->fresh()->hasFeature('baileys_gateway'));
        $this->assertFalse($meta->fresh()->hasFeature('baileys_gateway'));
        $this->assertFalse($off->fresh()->hasFeature('baileys_gateway'), 'an explicit switch-off is never overwritten');

        $migration->down();
        $this->assertFalse($used->fresh()->hasFeature('baileys_gateway'));
        $this->assertSame(false, $off->fresh()->getFeatureOverride('baileys_gateway'), 'rollback only removes what the migration wrote');
    }
}
