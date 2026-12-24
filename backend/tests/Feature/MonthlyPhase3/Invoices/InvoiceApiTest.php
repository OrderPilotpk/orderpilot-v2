<?php

namespace Tests\Feature\MonthlyPhase3\Invoices;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\Business;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner/manager and SuperAdmin invoice endpoints: tenant isolation, roles, reads with servicing off, audited mutations only with servicing on. */
class InvoiceApiTest extends TestCase
{
    use InvoiceFixtures;
    use RefreshDatabase;

    private const OWNER = '/api/v1/billing/subscription';

    private const ADMIN = '/api/v1/superadmin/subscription-billing';

    private function invoiceFor(Business $business, string $at = '2026-12-26 00:00:00'): SubscriptionInvoice
    {
        $sub = $this->subscription($business, $this->plan());
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');

        return app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->at($at));
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    public function test_owner_and_manager_read_their_invoices_with_servicing_off_but_an_operator_cannot(): void
    {
        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $business = $this->makeBusiness();
        $invoice = $this->invoiceFor($business);
        $owner = $this->ownerOf($business);
        $manager = $this->ownerOf($business, 'manager');
        $operator = $this->ownerOf($business, 'operator');

        foreach ([$owner, $manager] as $user) {
            $this->as($user, $business)->getJson(self::OWNER.'/invoices')->assertOk()
                ->assertJsonPath('data.0.id', $invoice->id)->assertJsonPath('data.0.invoice_number', $invoice->invoice_number)
                ->assertJsonPath('data.0.amount_minor', 450000)->assertJsonPath('meta.total', 1);
            $this->as($user, $business)->getJson(self::OWNER.'/invoices/'.$invoice->id)->assertOk()
                ->assertJsonPath('data.plan_snapshot.name', 'Growth')->assertJsonPath('data.status', 'open');
        }
        $this->as($operator, $business)->getJson(self::OWNER.'/invoices')->assertForbidden();
    }

    public function test_anonymous_requests_are_refused_everywhere(): void
    {
        $this->getJson(self::OWNER.'/invoices')->assertUnauthorized();
        $this->getJson(self::ADMIN.'/invoices')->assertUnauthorized();
        $this->postJson(self::ADMIN.'/invoices/'.\Illuminate\Support\Str::uuid().'/void', ['reason' => 'No session here'])->assertUnauthorized();
    }

    public function test_a_restaurant_never_reads_another_restaurants_invoice_payment_or_receipt(): void
    {
        $a = $this->makeBusiness();
        $b = $this->makeBusiness();
        $invoiceA = $this->invoiceFor($a);
        $paymentA = $this->verify($this->pendingPayment($invoiceA));
        $this->period(\App\Models\BusinessSubscription::find($invoiceA->subscription_id), '2027-01-01 00:00:00', '2027-02-01 00:00:00', $paymentA);
        $ownerB = $this->ownerOf($b);
        $ownerA = $this->ownerOf($a);

        $this->as($ownerB, $b)->getJson(self::OWNER.'/invoices')->assertOk()->assertJsonPath('meta.total', 0);
        $this->as($ownerB, $b)->getJson(self::OWNER.'/invoices/'.$invoiceA->id)->assertNotFound()->assertJsonPath('error.code', 'SUBSCRIPTION_INVOICE_NOT_FOUND');
        $this->as($ownerB, $b)->get(self::OWNER.'/invoices/'.$invoiceA->id.'/pdf')->assertNotFound();
        $this->as($ownerB, $b)->get(self::OWNER.'/payments/'.$paymentA->id.'/receipt')->assertNotFound();
        $this->as($ownerB, $a)->getJson(self::OWNER.'/invoices')->assertForbidden();           // not a member of A: cannot even claim A's tenant

        $this->as($ownerA, $a)->getJson(self::OWNER.'/invoices/'.$invoiceA->id)->assertOk();
        $this->as($ownerA, $a)->get(self::OWNER.'/payments/'.$paymentA->id.'/receipt')->assertOk();
    }

    public function test_the_invoice_pdf_downloads_for_the_owner_and_the_receipt_only_for_a_verified_payment(): void
    {
        $business = $this->makeBusiness();
        $invoice = $this->invoiceFor($business);
        $owner = $this->ownerOf($business);

        $pdf = $this->as($owner, $business)->get(self::OWNER.'/invoices/'.$invoice->id.'/pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString($invoice->invoice_number, $pdf->headers->get('Content-Disposition'));

        $payment = $this->pendingPayment($invoice);
        $this->as($owner, $business)->getJson(self::OWNER.'/payments/'.$payment->id.'/receipt')->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_RECEIPT_UNAVAILABLE');

        $this->verify($payment);
        $this->as($owner, $business)->getJson(self::OWNER.'/payments/'.$payment->id.'/receipt')->assertStatus(409)
            ->assertJsonPath('error.code', 'SUBSCRIPTION_RECEIPT_UNAVAILABLE');                // verified but no period written: refused, never invented

        $this->period(\App\Models\BusinessSubscription::find($invoice->subscription_id), '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $receipt = $this->as($owner, $business)->get(self::OWNER.'/payments/'.$payment->id.'/receipt')->assertOk();
        $this->assertStringStartsWith('%PDF', $receipt->getContent());

        $this->reverse($payment);
        $this->as($owner, $business)->getJson(self::OWNER.'/payments/'.$payment->id.'/receipt')->assertStatus(409);
    }

    public function test_the_owner_status_filter_and_unknown_ids(): void
    {
        $business = $this->makeBusiness();
        $this->invoiceFor($business);
        $owner = $this->ownerOf($business);

        $this->as($owner, $business)->getJson(self::OWNER.'/invoices?status=paid')->assertOk()->assertJsonPath('meta.total', 0);
        $this->as($owner, $business)->getJson(self::OWNER.'/invoices?status=bogus')->assertStatus(422);
        $this->as($owner, $business)->getJson(self::OWNER.'/invoices/'.\Illuminate\Support\Str::uuid())->assertNotFound();
        $this->as($owner, $business)->getJson(self::OWNER.'/invoices/not-a-uuid')->assertNotFound();
    }

    public function test_owners_cannot_use_the_superadmin_endpoints(): void
    {
        $business = $this->makeBusiness();
        $invoice = $this->invoiceFor($business);
        $owner = $this->ownerOf($business);

        $this->as($owner, $business)->getJson(self::ADMIN.'/invoices')->assertForbidden();
        $this->as($owner, $business)->postJson(self::ADMIN.'/invoices/'.$invoice->id.'/void', ['reason' => 'Trying it myself'])->assertForbidden();
        $this->assertSame('open', $invoice->refresh()->status);
    }

    public function test_superadmin_lists_filters_and_reads_invoices_with_servicing_off(): void
    {
        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $a = $this->makeBusiness();
        $b = $this->makeBusiness();
        $invoiceA = $this->invoiceFor($a);
        $this->invoiceFor($b, '2026-12-27 00:00:00');

        $this->actingAs($admin)->getJson(self::ADMIN.'/invoices')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.business_id', $b->id);
        $this->actingAs($admin)->getJson(self::ADMIN.'/invoices?business_id='.$a->id)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $invoiceA->id);
        $this->actingAs($admin)->getJson(self::ADMIN.'/invoices?search='.substr($invoiceA->invoice_number, -6))->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin)->getJson(self::ADMIN.'/invoices?status=void')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($admin)->getJson(self::ADMIN.'/invoices/'.$invoiceA->id)->assertOk()->assertJsonPath('data.receiving_accounts', []);
        $this->assertStringStartsWith('%PDF', $this->actingAs($admin)->get(self::ADMIN.'/invoices/'.$invoiceA->id.'/pdf')->assertOk()->getContent());
    }

    public function test_voiding_is_refused_while_servicing_is_off_and_audited_while_on(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $invoice = $this->invoiceFor($this->makeBusiness());

        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->actingAs($admin)->postJson(self::ADMIN.'/invoices/'.$invoice->id.'/void', ['reason' => 'Wrong plan on it'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->assertSame('open', $invoice->refresh()->status);

        config(['commercial_billing.monthly.servicing_enabled' => true]);
        $this->actingAs($admin)->postJson(self::ADMIN.'/invoices/'.$invoice->id.'/void', [])->assertStatus(422);
        $this->actingAs($admin)->postJson(self::ADMIN.'/invoices/'.$invoice->id.'/void', ['reason' => 'abc'])->assertStatus(422);
        $this->actingAs($admin)->postJson(self::ADMIN.'/invoices/'.$invoice->id.'/void', ['reason' => 'Wrong plan on it'])->assertOk()
            ->assertJsonPath('data.status', 'void')->assertJsonPath('data.void_reason', 'Wrong plan on it')->assertJsonPath('data.void_by', $admin->id);
        $this->actingAs($admin)->postJson(self::ADMIN.'/invoices/'.$invoice->id.'/void', ['reason' => 'Wrong plan on it'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_INVOICE_NOT_OPEN');
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $invoice->business_id, 'action' => 'subscription_invoice.voided', 'actor_id' => $admin->id]);
    }

    public function test_the_reactivation_endpoint_needs_servicing_a_lapsed_subscription_and_a_current_subscription(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->makeBusiness();
        $sub = $this->subscription($business, $this->plan());
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $url = self::ADMIN.'/businesses/'.$business->id.'/reactivation-invoice';

        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->actingAs($admin)->postJson($url, ['reason' => 'Customer is back'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        config(['commercial_billing.monthly.servicing_enabled' => true]);
        $this->actingAs($admin)->postJson(self::ADMIN.'/businesses/'.$this->makeBusiness()->id.'/reactivation-invoice', ['reason' => 'Customer is back'])->assertNotFound();

        \Carbon\CarbonImmutable::setTestNow('2026-12-15 00:00:00');
        $this->actingAs($admin)->postJson($url, ['reason' => 'Customer is back'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_STILL_COVERED');
        \Carbon\CarbonImmutable::setTestNow('2027-01-03 00:00:00');
        $this->actingAs($admin)->postJson($url, ['reason' => 'Customer is back'])->assertCreated()->assertJsonPath('data.kind', 'reactivation');
        \Carbon\CarbonImmutable::setTestNow();
    }
}
