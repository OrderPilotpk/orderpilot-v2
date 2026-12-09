<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Models\SubscriptionPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The additive `activated_period` of a verified payment in the owner payment read. */
class OwnerPaymentActivatedPeriodTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
    }

    public function test_a_verified_payment_reports_the_period_it_activated_and_others_do_not(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $read = fn () => $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/billing/subscription/payments/'.$payment->id)->assertOk()->json('data');

        $this->assertNull($read()['activated_period']);

        $this->adminPost($this->admin(), 'payments/'.$payment->id.'/verify', ['received_amount_minor' => (int) $invoice->amount_minor])->assertOk();
        $period = $read()['activated_period'];
        $this->assertNotNull($period);
        $this->assertArrayHasKey('starts_at', $period);
        $this->assertArrayHasKey('ends_at', $period);
        $this->assertSame(SubscriptionPayment::VERIFIED, $read()['status']);

        $this->adminPost($this->admin(), 'payments/'.$payment->id.'/reverse', ['reason' => 'Bank reversed the transfer'])->assertOk();
        $this->assertNull($read()['activated_period'], 'a reversed payment no longer reports a period');
    }
}
