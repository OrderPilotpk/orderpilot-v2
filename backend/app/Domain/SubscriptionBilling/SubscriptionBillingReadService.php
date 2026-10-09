<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class SubscriptionBillingReadService
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly BusinessServiceAccessPolicy $access,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function publicPlans(?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();

        return SubscriptionPlanVersion::query()
            ->with('plan')
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $at))
            ->whereHas('plan', fn ($query) => $query->where('is_active', true)->where('is_public', true))
            ->orderBy('plan_id')
            ->orderBy('version')
            ->get()
            ->map(fn (SubscriptionPlanVersion $version): array => $this->planVersion($version, false))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public function tenantOverview(Business $business, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $contract = $this->contracts->resolveForBusinessAt($business->id, $at);
        $subscription = BusinessSubscription::query()
            ->with(['planVersion.plan'])
            ->where('business_id', $business->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        $balances = $this->outstandingByCurrency($business->id);
        $decision = $this->access->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $at);
        $nextDueValue = SubscriptionInvoice::query()
            ->where('business_id', $business->id)
            ->where('invoice_status', 'finalized')
            ->where('outstanding_minor', '>', 0)
            ->orderBy('due_at')
            ->orderBy('id')
            ->value('due_at');
        $nextDue = $nextDueValue ? CarbonImmutable::parse((string) $nextDueValue) : null;
        $outstanding = $subscription === null
            ? 0
            : (int) ($balances->firstWhere('currency', strtoupper($subscription->currency))['outstanding_minor'] ?? 0);
        $isMonthly = $contract?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION;

        return [
            'billing_model' => $contract?->billing_model ?? 'unclassified',
            'subscription' => $subscription ? $this->subscription($subscription) : null,
            'next_payment_due_at' => $nextDue?->toIso8601String() ?? $subscription?->current_period_end?->toIso8601String(),
            'currency' => $subscription?->currency,
            'outstanding_minor' => $outstanding,
            'outstanding_balances' => $balances->values()->all(),
            'access' => [
                'new_managed_orders_allowed' => $decision['allowed'],
                'ai_automation_allowed' => $this->access->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $at)['allowed'],
                'restriction_reason' => $decision['reason_code'],
            ],
            'payment_submission' => [
                'eligible' => $isMonthly && $outstanding > 0,
                'reason_code' => ! $isMonthly ? 'MONTHLY_BILLING_NOT_ACTIVE' : ($outstanding > 0 ? null : 'NO_OUTSTANDING_SUBSCRIPTION_BALANCE'),
            ],
        ];
    }

    public function tenantInvoices(Business $business, array $filters): LengthAwarePaginator
    {
        $query = SubscriptionInvoice::query()->where('business_id', $business->id);
        $this->applyInvoiceFilters($query, $filters);
        $page = $query->orderByDesc('issued_at')->orderByDesc('id')->paginate($this->perPage($filters));
        $page->setCollection($page->getCollection()->map(fn (SubscriptionInvoice $invoice): array => $this->invoice($invoice)));

        return $page;
    }

    /** @return array<string, mixed> */
    public function tenantInvoice(Business $business, string $id): array
    {
        return $this->invoice(SubscriptionInvoice::query()->where('business_id', $business->id)->findOrFail($id), true);
    }

    public function adminBusinessInvoices(Business $business, array $filters): LengthAwarePaginator
    {
        $query = SubscriptionInvoice::query()->where('business_id', $business->id);
        $this->applyInvoiceFilters($query, $filters);
        if (! empty($filters['outstanding_only'])) {
            $query->where('invoice_status', 'finalized')->where('outstanding_minor', '>', 0);
        }
        $page = $query->orderByDesc('issued_at')->orderByDesc('id')->paginate($this->perPage($filters));
        $page->setCollection($page->getCollection()->map(fn (SubscriptionInvoice $invoice): array => $this->invoice($invoice)));

        return $page;
    }

    /** @return array<string, mixed> */
    public function adminBusinessInvoice(Business $business, string $id): array
    {
        return $this->invoice(SubscriptionInvoice::query()->where('business_id', $business->id)->findOrFail($id), true);
    }

    /** @return array<string, mixed> */
    public function adminOverview(): array
    {
        $now = CarbonImmutable::now();
        $monthlyBusinessIds = BusinessBillingContract::withoutGlobalScopes()
            ->where('billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->where('effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $now))
            ->pluck('business_id');
        $statusCounts = BusinessSubscription::query()
            ->whereNotNull('current_guard')
            ->whereIn('business_id', $monthlyBusinessIds)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();
        $receivables = SubscriptionInvoice::query()
            ->where('invoice_status', 'finalized')
            ->where('outstanding_minor', '>', 0)
            ->selectRaw('currency, SUM(outstanding_minor) as outstanding_minor, COUNT(*) as invoice_count')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn ($row): array => ['currency' => $row->currency, 'outstanding_minor' => (int) $row->outstanding_minor, 'invoice_count' => (int) $row->invoice_count])
            ->values()
            ->all();

        return [
            'subscriptions_by_status' => $statusCounts,
            'effective_monthly_businesses' => $monthlyBusinessIds->unique()->count(),
            'current_subscriptions' => array_sum($statusCounts),
            'outstanding_receivables' => $receivables,
            'unpaid_invoices' => SubscriptionInvoice::query()->where('invoice_status', 'finalized')->where('outstanding_minor', '>', 0)->count(),
            'pending_verification_payments' => SubscriptionPayment::query()->where('status', SubscriptionPayment::STATUS_PENDING)->count(),
            'suspended_subscriptions' => (int) ($statusCounts['suspended'] ?? 0),
        ];
    }

    public function adminBusinesses(array $filters): LengthAwarePaginator
    {
        $query = BusinessSubscription::query()->with(['business', 'planVersion.plan', 'invoices']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['plan_id'])) {
            $query->where('plan_id', $filters['plan_id']);
        }
        if (! empty($filters['payment_status'])) {
            $query->whereHas('business', fn ($business) => $business->whereHas('subscriptionInvoices', fn ($invoices) => $invoices->where('collection_status', $filters['payment_status'])));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->whereHas('business', fn ($business) => $business->where(fn ($nested) => $nested->where('name', 'like', "%{$search}%")->orWhere('slug', 'like', "%{$search}%")));
        }
        if (! empty($filters['renewal_from'])) {
            $query->where('current_period_end', '>=', $filters['renewal_from']);
        }
        if (! empty($filters['renewal_to'])) {
            $query->where('current_period_end', '<=', $filters['renewal_to']);
        }
        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $page = $query->orderBy($sort, $direction)->orderBy('id')->paginate($this->perPage($filters));
        $page->setCollection($page->getCollection()->map(fn (BusinessSubscription $subscription): array => $this->adminSubscription($subscription)));

        return $page;
    }

    /** @return array<string, mixed> */
    public function adminBusiness(Business $business): array
    {
        $subscription = BusinessSubscription::query()
            ->with(['business', 'planVersion.plan', 'invoices'])
            ->where('business_id', $business->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        $contract = $this->contracts->resolveForBusinessAt($business->id, CarbonImmutable::now());

        return [
            'business' => ['id' => $business->id, 'name' => $business->name, 'slug' => $business->slug],
            'billing_model' => $contract?->billing_model ?? 'unclassified',
            'subscription' => $subscription ? $this->adminSubscription($subscription) : null,
            'pending_verification_payments' => SubscriptionPayment::query()->where('business_id', $business->id)->where('status', SubscriptionPayment::STATUS_PENDING)->count(),
            'outstanding_balances' => $this->outstandingByCurrency($business->id)->values()->all(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function adminPlans(): array
    {
        return SubscriptionPlanVersion::query()
            ->with('plan')
            ->orderBy('plan_id')
            ->orderByDesc('version')
            ->get()
            ->map(fn (SubscriptionPlanVersion $version): array => $this->planVersion($version, true))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public function adminPlanDetail(\App\Models\Plan $plan, ?CarbonImmutable $at = null): array
    {
        $versions = SubscriptionPlanVersion::query()
            ->with(['creator', 'plan'])
            ->where('plan_id', $plan->id)
            ->orderByDesc('version')
            ->get();

        $now = $at ?? CarbonImmutable::now();
        $currentVersion = $versions->first(function (SubscriptionPlanVersion $v) use ($now) {
            return $v->effective_from->lessThanOrEqualTo($now)
                && ($v->effective_until === null || $v->effective_until->greaterThan($now));
        });

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'currency' => $currentVersion ? $currentVersion->currency : ($plan->currency ?? 'PKR'),
            'price_minor' => $currentVersion ? (int) $currentVersion->price_minor : null,
            'price_monthly' => $currentVersion ? (int) intdiv((int) $currentVersion->price_minor, 100) : null,
            'max_staff_users' => $currentVersion ? (int) $currentVersion->staff_limit : null,
            'staff_limit' => $currentVersion ? (int) $currentVersion->staff_limit : null,
            'features' => $currentVersion ? ($currentVersion->features_snapshot ?? []) : [],
            'is_active' => (bool) $plan->is_active,
            'is_public' => (bool) $plan->is_public,
            'current_version' => $currentVersion ? $this->planVersion($currentVersion, true) : null,
            'versions' => $versions->map(function (SubscriptionPlanVersion $version): array {
                return [
                    'id' => $version->id,
                    'version' => (int) $version->version,
                    'price_minor' => (int) $version->price_minor,
                    'currency' => $version->currency,
                    'staff_limit' => (int) $version->staff_limit,
                    'features' => $version->features_snapshot ?? [],
                    'effective_from' => $version->effective_from?->toIso8601String(),
                    'effective_until' => $version->effective_until?->toIso8601String(),
                    'reason' => $version->reason,
                    'created_by' => $version->created_by,
                    'creator' => $version->creator ? [
                        'id' => $version->creator->id,
                        'name' => $version->creator->name,
                        'email' => $version->creator->email,
                    ] : null,
                    'created_at' => $version->created_at?->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function subscription(BusinessSubscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'status' => $subscription->status,
            'plan' => $subscription->planVersion ? $this->planVersion($subscription->planVersion, false) : null,
            'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'current_period_start' => $subscription->current_period_start?->toIso8601String(),
            'current_period_end' => $subscription->current_period_end?->toIso8601String(),
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
        ];
    }

    /** @return array<string, mixed> */
    private function adminSubscription(BusinessSubscription $subscription): array
    {
        $invoices = $subscription->relationLoaded('invoices') ? $subscription->invoices : collect();

        return $this->subscription($subscription) + [
            'business' => ['id' => $subscription->business?->id, 'name' => $subscription->business?->name, 'slug' => $subscription->business?->slug],
            'amount_due_minor' => (int) $invoices->where('invoice_status', 'finalized')->sum('outstanding_minor'),
            'current_invoice' => ($current = $invoices->first(fn (SubscriptionInvoice $invoice) => $invoice->period_start?->equalTo($subscription->current_period_start))) ? $this->invoice($current) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function invoice(SubscriptionInvoice $invoice, bool $detail = false): array
    {
        $row = [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'subscription_id' => $invoice->subscription_id,
            'plan_version_id' => $invoice->plan_version_id,
            'period_start' => $invoice->period_start?->toIso8601String(),
            'period_end' => $invoice->period_end?->toIso8601String(),
            'amount_minor' => (int) $invoice->amount_minor,
            'adjustments_minor' => (int) $invoice->adjustments_minor,
            'final_payable_minor' => (int) $invoice->final_payable_minor,
            'settled_minor' => (int) $invoice->settled_minor,
            'outstanding_minor' => (int) $invoice->outstanding_minor,
            'currency' => $invoice->currency,
            'invoice_status' => $invoice->invoice_status,
            'collection_status' => $invoice->collection_status,
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'due_at' => $invoice->due_at?->toIso8601String(),
            'finalized_at' => $invoice->finalized_at?->toIso8601String(),
            'plan_snapshot' => $invoice->plan_snapshot,
        ];
        if ($detail) {
            $row['receiving_accounts_snapshot'] = collect($invoice->receiving_accounts_snapshot ?? [])->map(fn (array $account): array => $this->safeReceivingAccount($account))->values()->all();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function planVersion(SubscriptionPlanVersion $version, bool $admin): array
    {
        $row = [
            'plan_id' => $version->plan_id,
            'version_id' => $version->id,
            'version' => (int) $version->version,
            'name' => $version->plan?->name,
            'description' => $version->plan?->description,
            'price_minor' => (int) $version->price_minor,
            'currency' => $version->currency,
            'staff_limit' => (int) $version->staff_limit,
            'features' => $version->features_snapshot ?? [],
        ];
        if ($admin) {
            $row += [
                'plan_active' => (bool) $version->plan?->is_active,
                'plan_public' => (bool) $version->plan?->is_public,
                'effective_from' => $version->effective_from?->toIso8601String(),
                'effective_until' => $version->effective_until?->toIso8601String(),
            ];
        }

        return $row;
    }

    private function applyInvoiceFilters($query, array $filters): void
    {
        if (! empty($filters['invoice_status'])) $query->where('invoice_status', $filters['invoice_status']);
        if (! empty($filters['collection_status'])) $query->where('collection_status', $filters['collection_status']);
        if (! empty($filters['period_start'])) $query->where('period_end', '>', $filters['period_start']);
        if (! empty($filters['period_end'])) $query->where('period_start', '<', $filters['period_end']);
    }

    private function outstandingByCurrency(string $businessId): Collection
    {
        return SubscriptionInvoice::query()
            ->where('business_id', $businessId)
            ->where('invoice_status', 'finalized')
            ->where('outstanding_minor', '>', 0)
            ->selectRaw('currency, SUM(outstanding_minor) as outstanding_minor')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn ($row): array => ['currency' => strtoupper($row->currency), 'outstanding_minor' => (int) $row->outstanding_minor]);
    }

    /** @return array<string, mixed> */
    private function safeReceivingAccount(array $account): array
    {
        return collect($account)->only(['method', 'label', 'provider_name', 'account_title', 'account_number', 'iban', 'raast_id', 'instructions'])->all();
    }

    private function perPage(array $filters): int
    {
        return min(100, max(1, (int) ($filters['per_page'] ?? 20)));
    }
}
