<?php

namespace Tests\Feature\MonthlyPhase3\Integration;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\InvoiceReversalPort;
use App\Domain\CommercialBilling\Subscriptions\Payments\InvoiceServiceReversal;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\BusinessMember;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/**
 * The four Phase 3 workstreams wired together with NO test doubles: lifecycle (W1), invoices (W2), payments (W3), notices (W4),
 * driven through the real HTTP endpoints for the money steps.
 */
class SubscriptionEndToEndTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use LifecycleFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.notices_mode' => 'observe',
            'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local',
        ]);
        $this->setGrace(72);
        Storage::fake('local');
        $this->configureWalletReceivingAccounts();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').\Illuminate\Support\Str::uuid());
    }

    private function pay(User $owner, $business, SubscriptionInvoice $invoice): string
    {
        $body = [
            'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => (string) \App\Models\CommercialReceivingAccount::query()->where('method', 'bank_transfer')->value('id'),
            'reference' => 'TRX-'.random_int(100000, 999999), 'accepted_plan_version_id' => (string) $invoice->plan_version_id,
            'accepted_amount_minor' => (int) $invoice->amount_minor, 'proof' => $this->png(),
        ];

        return $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id, 'Idempotency-Key' => 'k-'.uniqid()])
            ->post('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', $body, ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    public function test_the_real_seams_are_bound(): void
    {
        $this->assertInstanceOf(InvoiceServiceReversal::class, app(InvoiceReversalPort::class));
        $this->assertNotInstanceOf(\App\Domain\CommercialBilling\Entitlements\NullPlanEntitlementSource::class, app(\App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource::class));
        $this->assertNotNull(app(SubscriptionPeriodWriter::class));
    }

    public function test_issue_pay_verify_activate_renew_and_reverse_with_every_workstream_real(): void
    {
        $t0 = CarbonImmutable::parse('2026-03-05 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $version = $this->publishedVersion(['ai_bot', 'order_placement', 'web_ordering'], [], 500000);

        $subscription = app(SubscriptionService::class)->start($business, $version, $t0);
        $reader = app(SubscriptionStatusReader::class);

        // 1. Initial invoice (W2) for the new subscription.
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $t0);
        $this->assertNotNull($invoice, 'an initial invoice is issued');
        $this->assertSame('open', $invoice->status);
        $this->assertSame(500000, (int) $invoice->amount_minor);

        // 2. The owner submits a payment through the API (W3); nothing is covered yet.
        $paymentId = $this->pay($owner, $business, $invoice);
        $this->assertSame(0, SubscriptionPeriod::query()->count(), 'pending never extends coverage');

        // 3. A different SuperAdmin verifies: the invoice is paid and the REAL writer creates the period (W1).
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$paymentId.'/verify', ['received_amount_minor' => 500000])->assertOk();
        $this->assertSame('paid', $invoice->fresh()->status);
        $period = SubscriptionPeriod::query()->sole();
        $this->assertSame($t0->toDateTimeString(), $period->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-04-05 09:00:00', $period->ends_at->utc()->toDateTimeString());
        $this->assertSame('active', $reader->statusFor($business, $t0->addDay())->state->value ?? (string) $reader->statusFor($business, $t0->addDay())->state);

        // 4. Renewal invoice appears inside the lead window; paying it early keeps the purchased days (contiguous period).
        $leadStart = CarbonImmutable::parse('2026-03-29 09:00:00', 'UTC');
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $leadStart->subSecond()), 'not before the 7-day lead');
        CarbonImmutable::setTestNow($leadStart);
        $renewal = app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $leadStart);
        $this->assertNotNull($renewal);
        $this->assertSame('renewal', $renewal->kind);
        $renewalPayment = $this->pay($owner, $business, $renewal);
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$renewalPayment.'/verify', ['received_amount_minor' => 500000])->assertOk();
        $second = SubscriptionPeriod::query()->orderBy('starts_at')->get()->last();
        $this->assertSame('2026-04-05 09:00:00', $second->starts_at->utc()->toDateTimeString(), 'early renewal starts where the covered period ends');
        $this->assertSame('2026-05-05 09:00:00', $second->ends_at->utc()->toDateTimeString());

        // 5. Reversing the renewal voids its period, reopens its invoice and leaves the first period untouched.
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$renewalPayment.'/reverse', ['reason' => 'bank returned the transfer'])->assertOk();
        $this->assertSame(SubscriptionPayment::REVERSED, SubscriptionPayment::query()->findOrFail($renewalPayment)->status);
        $this->assertNotNull($second->fresh()->voided_at);
        $this->assertSame('open', $renewal->fresh()->status);
        $this->assertSame(1, SubscriptionInvoice::query()->where('status', 'open')->count());
        $at = CarbonImmutable::parse('2026-04-10 00:00:00', 'UTC');
        $this->assertNotSame('active', (string) ($reader->statusFor($business, $at)->state->value ?? $reader->statusFor($business, $at)->state), 'coverage ended with the first period');

        // 6. Notices were recorded (observe mode), none delivered.
        $this->assertGreaterThan(0, DB::table('commercial_notification_events')->where('business_id', $business->id)->count());
        $this->assertSame(0, DB::table('commercial_notification_events')->where('business_id', $business->id)->where('generation_mode', '<>', 'observe')->count());
    }
}
