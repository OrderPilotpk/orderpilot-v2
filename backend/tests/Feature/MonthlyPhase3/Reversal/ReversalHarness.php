<?php

namespace Tests\Feature\MonthlyPhase3\Reversal;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\CollectedPayments;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionLedgerInvariants;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\Support\ConfiguresWalletReceivingAccounts;

/**
 * Drives the REAL services (subscription, invoice, payment) on a controlled clock for the reversal scenario matrix
 * (docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md). Nothing is faked: the period writer, the invoice service, the guard triggers
 * and the audit trail are the production ones. Subscription start: 2026-03-05 09:00 UTC, no trial unless asked, UTC business.
 */
trait ReversalHarness
{
    use ConfiguresWalletReceivingAccounts;
    use LifecycleFixtures;

    protected Business $business;

    protected BusinessSubscription $sub;

    protected SubscriptionPlanVersion $v1;

    protected User $owner;

    protected User $verifier;

    protected User $reverser;

    private int $refSeq = 0;

    protected function bootScenario(?string $trialEnds = null, int $price = 500000): void
    {
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        Storage::fake('local');
        if (! CommercialReceivingAccount::query()->where('method', 'bank_transfer')->where('is_active', true)->exists()) {
            $this->configureWalletReceivingAccounts();                     // a shared (PostgreSQL) database keeps them between tests
        }
        $this->setGrace(72);
        $this->clock('2026-03-05 09:00:00');
        $this->business = $this->monthlyBusiness($trialEnds ? $this->at('2026-03-01 09:00:00') : null, $trialEnds ? $this->at($trialEnds) : null, 'UTC');
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->verifier = User::factory()->create(['is_superadmin' => true]);
        $this->reverser = User::factory()->create(['is_superadmin' => true]);
        $this->v1 = $this->publishedVersion(['ai_bot', 'order_placement', 'web_ordering'], [], $price);
        $this->sub = app(SubscriptionService::class)->start($this->business, $this->v1, CarbonImmutable::now());
    }

    protected function clock(string $utc): CarbonImmutable
    {
        $at = CarbonImmutable::parse($utc, 'UTC');
        CarbonImmutable::setTestNow($at);
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

        return $at;
    }

    protected function tearDownScenario(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
    }

    protected function issue(?string $at = null): ?SubscriptionInvoice
    {
        $now = $at ? $this->clock($at) : CarbonImmutable::now();

        return app(SubscriptionInvoiceService::class)->issueDue($this->sub->id, $now);
    }

    protected function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').\Illuminate\Support\Str::uuid());
    }

    /** Submits a payment for the invoice with explicit consent to THAT invoice's terms (or the given ones). */
    protected function pay(SubscriptionInvoice $invoice, ?string $reference = null, array $over = []): SubscriptionPayment
    {
        $input = $over + [
            'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => (string) CommercialReceivingAccount::query()->where('method', 'bank_transfer')->value('id'),
            'reference' => $reference ?? 'TRX-'.strtoupper(bin2hex(random_bytes(5))).(++$this->refSeq), 'accepted_plan_version_id' => (string) $invoice->plan_version_id,
            'accepted_amount_minor' => (int) $invoice->amount_minor, 'terms_acknowledged' => true, 'idempotency_key' => 'k-'.uniqid('', true),
        ];

        return app(SubscriptionPaymentService::class)->submit((string) $this->business->id, (string) $invoice->id, $input, $this->proof(), (string) $this->owner->id)[0];
    }

    protected function verifyPayment(SubscriptionPayment $payment, ?string $at = null): SubscriptionPayment
    {
        if ($at !== null) {
            $this->clock($at);
        }

        return app(SubscriptionPaymentService::class)->verify((string) $payment->id, (string) $this->verifier->id, (int) $payment->amount_minor);
    }

    protected function reversePayment(SubscriptionPayment $payment, ?string $at = null, string $reason = 'Bank recalled the transfer'): SubscriptionPayment
    {
        if ($at !== null) {
            $this->clock($at);
        }

        return app(SubscriptionPaymentService::class)->reverse((string) $payment->id, $reason, (string) $this->reverser->id);
    }

    /** Issues (if due), pays and verifies in one go; returns [invoice, payment]. */
    protected function payAndVerify(SubscriptionInvoice $invoice, ?string $at = null, ?string $reference = null): array
    {
        if ($at !== null) {
            $this->clock($at);
        }
        $payment = $this->verifyPayment($this->pay($invoice, $reference));

        return [$invoice->refresh(), $payment];
    }

    protected function state(?string $at = null): string
    {
        return (string) app(SubscriptionStatusReader::class)->statusOf($this->sub->fresh(), $at ? $this->at($at) : CarbonImmutable::now())->state;
    }

    protected function openInvoice(): ?SubscriptionInvoice
    {
        return SubscriptionInvoice::query()->where('subscription_id', $this->sub->id)->where('status', 'open')->first();
    }

    protected function livePeriods(): \Illuminate\Support\Collection
    {
        return SubscriptionPeriod::query()->where('subscription_id', $this->sub->id)->whereNull('voided_at')->orderBy('starts_at')->get();
    }

    protected function periodOf(SubscriptionPayment $payment): ?SubscriptionPeriod
    {
        return SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->first();
    }

    protected function collected(): int
    {
        return CollectedPayments::totalMinor((string) $this->business->id);
    }

    protected function assertLedger(string $when = ''): void
    {
        $this->assertSame([], SubscriptionLedgerInvariants::violations((string) $this->sub->id), 'ledger invariants '.$when);
    }

    protected function utc($value): string
    {
        return CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i');
    }

    /** Publishes version 2 of the plan of $this->v1 and schedules it for $effective with a recorded consent (no notice period needed). */
    protected function scheduleV2(string $effective, int $price): SubscriptionPlanVersion
    {
        SubscriptionPlanVersion::query()->where('plan_id', $this->v1->plan_id)->update(['status' => 'superseded']);
        $v2 = $this->versionOf(SubscriptionPlan::findOrFail($this->v1->plan_id), 2, ['ai_bot', 'order_placement', 'web_ordering'], [], $price, 'Growth');
        app(SubscriptionService::class)->schedulePlanChange((string) $this->sub->id, (string) $v2->id, $this->at($effective), 'Customer agreed to the new price', (string) $this->verifier->id, 'signed-consent-1', null, CarbonImmutable::now());

        return $v2;
    }
}
