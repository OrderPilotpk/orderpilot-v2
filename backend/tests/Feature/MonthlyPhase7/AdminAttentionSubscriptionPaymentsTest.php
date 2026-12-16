<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Invoices\InvoiceFixtures;
use Tests\TestCase;

/** Needs attention counts a monthly subscription payment exactly while it waits for verification, and leaks no proof or reference. */
class AdminAttentionSubscriptionPaymentsTest extends TestCase
{
    use InvoiceFixtures;
    use RefreshDatabase;

    public function test_a_pending_subscription_payment_is_listed_once_until_it_is_verified(): void
    {
        $business = $this->makeBusiness();
        $sub = $this->subscription($business, $this->plan(450000, 'Growth'));
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
        $payment = $this->pendingPayment($invoice, 'SECRET-REF-1');
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);

        $n = $this->actingAs($admin)->getJson('/api/v1/superadmin/notifications')->assertOk();
        $this->assertSame(1, $n->json('data.pending_subscription_payments.count'));
        $this->assertSame($payment->id, $n->json('data.pending_subscription_payments.items.0.id'));
        $this->assertSame($business->name, $n->json('data.pending_subscription_payments.items.0.business_name'));
        $this->assertStringNotContainsString('SECRET-REF-1', $n->getContent());

        $this->verify($payment);
        $this->assertSame(0, $this->actingAs($admin)->getJson('/api/v1/superadmin/notifications')->json('data.pending_subscription_payments.count'));
    }
}
