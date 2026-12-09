<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Servicing availability is readable up front (so the screens can disable and explain mutating controls instead of failing with a 409), and
 * the SuperAdmin payment API names the period a verified payment actually activated, not the invoice's expected start.
 */
class ServicingAvailabilityAndActivatedPeriodTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
    }

    public function test_the_superadmin_status_endpoint_reports_the_rollout_controls_and_is_never_gated(): void
    {
        $admin = $this->admin();
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.notices_mode' => 'shadow', 'commercial_billing.monthly.onboarding_enabled' => false, 'commercial_billing.monthly.plan_publication_enabled' => true]);
        $this->adminGet($admin, 'status')->assertOk()->assertExactJson(['data' => ['servicing_enabled' => true, 'notices_mode' => 'shadow', 'onboarding_enabled' => false, 'plan_publication_enabled' => true]]);

        config(['commercial_billing.monthly.servicing_enabled' => false, 'commercial_billing.monthly.notices_mode' => 'off', 'commercial_billing.monthly.plan_publication_enabled' => false]);
        $this->adminGet($admin, 'status')->assertOk()->assertJsonPath('data.servicing_enabled', false)->assertJsonPath('data.notices_mode', 'off')->assertJsonPath('data.plan_publication_enabled', false);
    }

    public function test_the_status_endpoint_refuses_anonymous_owners_and_tenant_users(): void
    {
        [$business, $owner] = $this->monthlyBusiness();
        $this->getJson('/api/v1/superadmin/subscription-billing/status')->assertUnauthorized();
        $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/superadmin/subscription-billing/status')->assertForbidden();
    }

    public function test_the_shipped_rollout_defaults_report_everything_off(): void
    {
        $defaults = (require base_path('config/commercial_billing.php'))['monthly'];
        config(['commercial_billing.monthly' => $defaults]);
        $this->adminGet($this->admin(), 'status')->assertOk()->assertJsonPath('data.servicing_enabled', false)->assertJsonPath('data.onboarding_enabled', false)->assertJsonPath('data.plan_publication_enabled', false);
    }

    public function test_the_owner_subscription_read_carries_the_servicing_flag_and_reads_work_while_off(): void
    {
        [$business, $owner] = $this->monthlyBusiness();
        $read = fn () => $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/billing/subscription');

        config(['commercial_billing.monthly.servicing_enabled' => true]);
        $read()->assertOk()->assertJsonPath('data.servicing.enabled', true);
        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $read()->assertOk()->assertJsonPath('data.servicing.enabled', false);
    }

    public function test_the_superadmin_payment_api_returns_the_activated_period_with_its_id_and_not_the_invoice_expected_start(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();

        $this->assertNull($this->adminGet($admin, 'payments/'.$payment->id)->assertOk()->json('data.activated_period'), 'nothing activated yet');

        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => (int) $invoice->amount_minor])->assertOk();
        $detail = $this->adminGet($admin, 'payments/'.$payment->id)->assertOk()->json('data.activated_period');
        $this->assertNotNull($detail);
        $this->assertEqualsCanonicalizing(['starts_at', 'ends_at', 'period_id'], array_keys($detail));
        $this->assertNotEmpty($detail['period_id']);

        $listed = collect($this->adminGet($admin, 'payments')->assertOk()->json('data'))->firstWhere('id', (string) $payment->id);
        $this->assertSame($detail, $listed['activated_period'], 'the queue row and the detail agree');

        $this->adminPost($this->admin(), 'payments/'.$payment->id.'/reverse', ['reason' => 'Bank reversed the transfer'])->assertOk();
        $this->assertNull($this->adminGet($admin, 'payments/'.$payment->id)->json('data.activated_period'), 'a reversed payment reports no period');
    }
}
