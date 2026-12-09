<?php

namespace Tests\Feature\MonthlyPhase3\Invoices;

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
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase1\MonthlyFixtures;

/**
 * Builders for the invoice tests. Subscriptions, periods and payments are inserted directly (the lifecycle and payment streams are not
 * merged yet); nothing here calls an invoice service.
 */
trait InvoiceFixtures
{
    use MonthlyFixtures;

    protected function plan(int $priceMinor = 450000, string $name = 'Growth', array $features = ['order_placement', 'analytics'], array $limits = ['ai_daily_runs' => 500]): SubscriptionPlanVersion
    {
        $plan = SubscriptionPlan::create(['slug' => 'p-'.Str::lower(Str::random(8)), 'internal_name' => $name, 'status' => 'published', 'visibility' => 'public', 'display_order' => 1, 'is_recommended' => false, 'ever_published' => true]);

        return $this->version($plan, 1, $priceMinor, $name, $features, $limits);
    }

    protected function version(SubscriptionPlan $plan, int $number, int $priceMinor, string $name, array $features = ['order_placement'], array $limits = []): SubscriptionPlanVersion
    {
        SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->where('status', 'published')->get()->each->update(['status' => 'superseded']);

        return SubscriptionPlanVersion::create([
            'plan_id' => $plan->id, 'version' => $number, 'name' => $name, 'description' => 'Plan '.$name, 'price_minor' => $priceMinor, 'currency' => 'PKR', 'interval' => 'month',
            'features' => $features, 'limits' => $limits, 'status' => 'published', 'published_at' => now(),
        ]);
    }

    protected function subscription(Business $business, SubscriptionPlanVersion $version, array $over = []): BusinessSubscription
    {
        return BusinessSubscription::create(array_merge([
            'business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'started_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
            'anchor_day' => 1, 'timezone' => 'UTC', 'cancel_at_period_end' => false, 'current_guard' => BusinessSubscription::GUARD_CURRENT, 'lock_version' => 0,
        ], $over));
    }

    /** A non-voided coverage period written directly (a complimentary one needs no payment row). */
    protected function period(BusinessSubscription $sub, string $start, string $end, ?SubscriptionPayment $payment = null, ?string $versionId = null): SubscriptionPeriod
    {
        return SubscriptionPeriod::create([
            'business_id' => $sub->business_id, 'subscription_id' => $sub->id, 'plan_version_id' => $versionId ?? $sub->plan_version_id,
            'starts_at' => CarbonImmutable::parse($start, 'UTC'), 'ends_at' => CarbonImmutable::parse($end, 'UTC'),
            'source' => $payment ? SubscriptionPeriod::SOURCE_PAYMENT : SubscriptionPeriod::SOURCE_COMPLIMENTARY, 'subscription_payment_id' => $payment?->id, 'reason' => $payment ? null : 'test coverage',
        ]);
    }

    protected function pendingPayment(SubscriptionInvoice $invoice, ?string $ref = null): SubscriptionPayment
    {
        $ref ??= 'REF-'.Str::upper(Str::random(8));

        return SubscriptionPayment::create([
            'business_id' => $invoice->business_id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => $invoice->amount_minor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'external_reference' => $ref, 'reference_key' => 'bank_transfer:'.$ref, 'status' => SubscriptionPayment::PENDING, 'accepted_plan_version_id' => $invoice->plan_version_id,
            'accepted_amount_minor' => $invoice->amount_minor, 'accepted_at' => now(), 'submitted_by_id' => (string) Str::uuid(), 'submitted_at' => now(), 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    /** Verifies a payment the way the payment stream will (as another actor), paying the invoice. */
    protected function verify(SubscriptionPayment $payment, string $at = '2026-12-20 10:00:00'): SubscriptionPayment
    {
        $payment->forceFill(['status' => SubscriptionPayment::VERIFIED, 'verified_by_id' => (string) Str::uuid(), 'verified_at' => CarbonImmutable::parse($at, 'UTC'), 'verified_amount_minor' => $payment->amount_minor])->save();
        SubscriptionInvoice::query()->whereKey($payment->subscription_invoice_id)->update(['status' => 'paid', 'paid_at' => CarbonImmutable::parse($at, 'UTC')]);

        return $payment->refresh();
    }

    protected function reverse(SubscriptionPayment $payment, string $at = '2026-12-21 10:00:00'): SubscriptionPayment
    {
        $payment->forceFill(['status' => SubscriptionPayment::REVERSED, 'reversed_by_id' => (string) Str::uuid(), 'reversed_at' => CarbonImmutable::parse($at, 'UTC'), 'reverse_reason' => 'Bank recalled the transfer'])->save();

        return $payment->refresh();
    }

    protected function ownerOf(Business $business, string $role = 'owner'): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    protected function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }
}
