<?php

namespace Tests\Feature\Phase10;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 10 release gate: with no billing environment variable set, every billing activation switch is OFF and no policy value
 * (grace length, add-on price, Meta pass-through) has a default. Run in the default test environment, which sets none of them.
 */
class BillingFlagDefaultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_activation_flag_is_off_and_no_policy_value_is_invented(): void
    {
        foreach (['COMMERCIAL_PAYG_COMMISSION_V2', 'COMMERCIAL_ADDON_PURCHASES_ENABLED', 'COMMERCIAL_ACCESS_LIFECYCLE_MODE', 'COMMERCIAL_ACCESS_GRACE_HOURS', 'META_BILLING_CAPTURE_ENABLED'] as $key) {
            $this->assertFalse(isset($_SERVER[$key]) || getenv($key) !== false, "{$key} must not be set by the test environment");
        }

        $this->assertNull(config('commercial_billing.prepaid_enabled'), 'the rollout gate is gone: every restaurant is pay-as-you-go');
        $this->assertFalse(config('commercial_billing.payg_commission_v2'));
        $this->assertFalse(config('commercial_billing.addon_purchases_enabled'));
        $this->assertSame('off', config('commercial_billing.access_lifecycle.mode'));
        $this->assertNull(config('commercial_billing.access_lifecycle.grace_hours'), 'no grace length is configured by default (72 h is only a proposal)');
        $this->assertFalse((bool) config('services.meta.billing_capture_enabled', false));
    }

    public function test_the_superadmin_config_report_shows_every_switch_off_and_the_unbuilt_features_as_not_implemented(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $data = $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/prepaid/config')->assertOk()->json('data');

        foreach ($data['items'] as $item) {
            if ($item['kind'] === 'switch') {
                $this->assertSame('off', $item['state'], $item['key'].' must be OFF by default');
            }
        }
        $grace = collect($data['items'])->firstWhere('key', 'COMMERCIAL_ACCESS_GRACE_HOURS');
        $this->assertSame('not_configured', $grace['state']);
        $this->assertSame(['not_implemented', 'not_implemented'], [$data['facts']['meta_pass_through'], $data['facts']['automatic_addon_renewal']]);
        $this->assertSame(0, $data['facts']['addon_skus_sellable_now']);
    }
}
