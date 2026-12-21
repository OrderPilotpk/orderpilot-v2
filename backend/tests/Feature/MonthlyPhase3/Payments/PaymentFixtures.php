<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase1\MonthlyFixtures;
use Tests\Support\ConfiguresWalletReceivingAccounts;

/** Builders for the W3 payment tests. The period writer is a test double until the lifecycle workstream (W1) is merged. */
trait PaymentFixtures
{
    use ConfiguresWalletReceivingAccounts;
    use MonthlyFixtures;

    protected FakePeriodWriter $writer;

    protected function bootPayments(): void
    {
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->configureWalletReceivingAccounts();
        $this->writer = new FakePeriodWriter;
        $this->app->instance(SubscriptionPeriodWriter::class, $this->writer);
    }

    /** @return array{0: Business, 1: User, 2: BusinessSubscription, 3: SubscriptionInvoice} */
    protected function monthlyBusiness(int $amount = 250000, array $invoice = []): array
    {
        $business = $this->makeBusiness();
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $plan = SubscriptionPlan::query()->create(['slug' => 'p-'.Str::lower(Str::random(8)), 'internal_name' => 'Growth', 'status' => 'published', 'visibility' => 'public']);
        $version = SubscriptionPlanVersion::query()->create(['plan_id' => $plan->id, 'version' => 1, 'name' => 'Growth', 'price_minor' => $amount, 'currency' => 'PKR', 'interval' => 'month', 'features' => [], 'limits' => [], 'status' => 'published', 'published_at' => now()]);
        $sub = BusinessSubscription::query()->create(['business_id' => $business->id, 'plan_id' => $plan->id, 'plan_version_id' => $version->id, 'started_at' => now()->subDays(20), 'anchor_day' => 1, 'timezone' => 'UTC', 'current_guard' => 'current']);
        $inv = $this->invoice($sub, $version, $amount, $invoice);

        return [$business, $owner, $sub, $inv];
    }

    protected function invoice(BusinessSubscription $sub, SubscriptionPlanVersion $version, int $amount, array $over = []): SubscriptionInvoice
    {
        $start = $over['expected_period_start'] ?? now()->addDays(2);
        unset($over['expected_period_start']);

        return SubscriptionInvoice::query()->create($over + [
            'invoice_number' => 'OPS-'.Str::upper(Str::random(10)), 'business_id' => $sub->business_id, 'subscription_id' => $sub->id, 'plan_version_id' => $version->id,
            'plan_snapshot' => ['name' => 'Growth', 'version' => 1, 'price_minor' => $amount], 'amount_minor' => $amount, 'currency' => 'PKR', 'kind' => 'initial',
            'expected_period_start' => $start, 'issued_at' => now()->subDay(), 'due_at' => now()->addDays(5), 'status' => 'open', 'terms_changed' => false,
            'issue_key' => 'k-'.Str::uuid(),
        ]);
    }

    protected function admin(): User
    {
        return User::factory()->create(['is_superadmin' => true]);
    }

    protected function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    protected function accountId(string $method = 'bank_transfer'): string
    {
        return (string) \App\Models\CommercialReceivingAccount::query()->where('method', $method)->value('id');
    }

    /**
     * A real 1x1 PNG that passes the proof signature checks. Each call is a DIFFERENT file (a unique trailer after the image) unless `$salt`
     * is given, because one screenshot may back only one payment (QA-BILL-1); pass the same salt to upload the same file twice.
     */
    protected function png(string $name = 'proof.png', ?string $salt = null): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').($salt ?? Str::uuid()->toString()));
    }

    /** @return array<string, mixed> */
    protected function body(SubscriptionInvoice $invoice, array $over = []): array
    {
        return $over + [
            'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => $this->accountId(), 'reference' => 'TRX-'.random_int(100000, 999999),
            'accepted_plan_version_id' => (string) $invoice->plan_version_id, 'accepted_amount_minor' => (int) $invoice->amount_minor, 'proof' => $this->png(),
        ];
    }

    protected function submit(User $user, Business $business, SubscriptionInvoice $invoice, array $over = [], ?string $key = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->withHeaders(['X-Business-Id' => $business->id, 'Idempotency-Key' => $key ?? 'key-'.Str::uuid()])
            ->post('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', $this->body($invoice, $over), ['Accept' => 'application/json']);
    }

    /** Submits through the API and returns the stored payment. */
    protected function pending(User $owner, Business $business, SubscriptionInvoice $invoice, array $over = []): SubscriptionPayment
    {
        $id = $this->submit($owner, $business, $invoice, $over)->assertCreated()->json('data.id');

        return SubscriptionPayment::query()->findOrFail($id);
    }

    protected function adminPost(User $admin, string $path, array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/'.$path, $data);
    }

    protected function adminGet(User $admin, string $path): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($admin)->getJson('/api/v1/superadmin/subscription-billing/'.$path);
    }
}

/** Stands in for the lifecycle workstream's period writer: one period per payment, idempotent, voidable. */
final class FakePeriodWriter implements SubscriptionPeriodWriter
{
    public int $activations = 0;

    public function activateForPayment(SubscriptionPayment $payment, CarbonImmutable $verifiedAt): SubscriptionPeriod
    {
        $this->activations++;
        $existing = SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->first();
        if ($existing) {
            return $existing;
        }
        $invoice = SubscriptionInvoice::query()->findOrFail($payment->subscription_invoice_id);

        return SubscriptionPeriod::query()->create([
            'business_id' => $payment->business_id, 'subscription_id' => $invoice->subscription_id, 'plan_version_id' => $invoice->plan_version_id,
            'starts_at' => $verifiedAt, 'ends_at' => $verifiedAt->addMonth(), 'source' => 'payment', 'subscription_payment_id' => $payment->id,
        ]);
    }

    public function voidForPayment(SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): ?SubscriptionPeriod
    {
        $period = SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->whereNull('voided_at')->first();
        $period?->update(['voided_at' => $at, 'voided_by_id' => $actorId, 'void_reason' => $reason]);

        return $period;
    }
}
