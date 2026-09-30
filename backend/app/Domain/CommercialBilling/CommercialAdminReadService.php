<?php

namespace App\Domain\CommercialBilling;

use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialBillingCollection;
use App\Models\OrderBillingEntry;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class CommercialAdminReadService
{
    public function __construct(private readonly CommercialReadService $read) {}

    public function overview(): array
    {
        $businesses = Business::query()->orderBy('name')->get();
        $entries = OrderBillingEntry::withoutGlobalScopes()->get();
        $statements = BusinessBillingStatement::withoutGlobalScopes()->get();
        $collections = CommercialBillingCollection::withoutGlobalScopes()->get();

        return [
            'active_billed_businesses' => $businesses->filter(fn (Business $business): bool => ($business->commercial_billing_status ?? 'active') === 'active'
                && BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->exists())->count(),
            'billable_orders' => $entries->where('billing_status', OrderBillingEntry::STATUS_CHARGED)->count(),
            'eligible_order_value' => $this->money((int) $entries->where('billing_status', OrderBillingEntry::STATUS_CHARGED)->sum('eligible_value_minor')),
            'gross_revenue' => $this->money((int) $statements->sum('gross_fee_minor')),
            'adjustments' => $this->money((int) $statements->sum('adjustments_minor')),
            'net_revenue' => $this->money((int) $statements->sum('final_payable_minor')),
            'collected' => $this->money((int) $collections->sum('amount_minor')),
            'outstanding' => $this->money((int) $statements->sum('outstanding_minor')),
            'currency' => 'PKR',
        ];
    }

    public function businesses(int $perPage = 20): LengthAwarePaginator
    {
        $paginator = Business::query()->orderBy('name')->paginate(min(100, max(1, $perPage)));
        $paginator->setCollection($paginator->getCollection()->map(fn (Business $business): array => $this->businessSummary($business)));
        return $paginator;
    }

    public function business(Business $business): array
    {
        return [
            'business' => ['id' => $business->id, 'name' => $business->name, 'slug' => $business->slug, 'currency' => $business->currency],
            'billing_status' => $business->commercial_billing_status ?? 'active',
            'overview' => $this->read->overview($business),
            'pricing_versions' => $this->pricingVersions($business),
        ];
    }

    public function pricingVersions(Business $business): Collection
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderByDesc('version')->get()->map(fn (BusinessBillingPricingVersion $version): array => [
            'id' => $version->id,
            'version' => (int) $version->version,
            'billing_model' => $version->billing_model,
            'rate_basis_points' => (int) $version->rate_basis_points,
            'percent' => $this->percent((int) $version->rate_basis_points),
            'minimum_fee_minor' => $version->minimum_fee_minor,
            'maximum_fee_minor' => $version->maximum_fee_minor,
            'billable_sources' => $version->billable_sources,
            'eligible_value_components' => $version->eligible_value_components,
            'discount_treatment' => $version->discount_treatment,
            'charge_trigger' => $version->charge_trigger,
            'billing_cycle' => $version->billing_cycle,
            'currency' => $version->currency,
            'effective_from' => $version->effective_from?->toIso8601String(),
            'effective_until' => $version->effective_until?->toIso8601String(),
            'created_by' => $version->created_by,
            'created_at' => $version->created_at?->toIso8601String(),
            'used' => $version->billingEntries()->exists(),
        ]);
    }

    public function orders(Business $business, array $filters = []): LengthAwarePaginator
    {
        return $this->read->orders($business, $filters);
    }

    /** @return array<string, mixed> */
    public function order(Business $business, string $entryId): array
    {
        return $this->read->order($business, $entryId);
    }

    public function statements(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        return $this->read->statements($business, $perPage);
    }

    public function statement(Business $business, string $statementId): array
    {
        $statement = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->whereKey($statementId)->firstOrFail();
        $row = $this->read->statement($business, $statementId);
        $row['collections'] = CommercialBillingCollection::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->orderBy('created_at')->get()->map(fn (CommercialBillingCollection $collection): array => [
            'id' => $collection->id,
            'amount' => $this->money((int) $collection->amount_minor, $collection->currency),
            'status' => $collection->status,
            'reference' => $collection->reference,
            'notes' => $collection->notes,
            'collected_at' => $collection->collected_at?->toIso8601String(),
            'recorded_by_id' => $collection->recorded_by_id,
            'reversal_of_id' => $collection->reversal_of_id,
        ])->values();
        return $row;
    }

    public function adjustments(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        $paginator = BillingAdjustment::withoutGlobalScopes()->where('business_id', $business->id)->latest()->paginate(min(100, max(1, $perPage)));
        $paginator->setCollection($paginator->getCollection()->map(fn (BillingAdjustment $adjustment): array => [
            'id' => $adjustment->id,
            'statement_id' => $adjustment->business_billing_statement_id,
            'order_billing_entry_id' => $adjustment->order_billing_entry_id,
            'type' => $adjustment->adjustment_type,
            'amount' => $this->money((int) $adjustment->amount_minor, $adjustment->currency),
            'reason' => $adjustment->reason,
            'reference' => $adjustment->reference,
            'recorded_by_id' => $adjustment->recorded_by_id,
            'created_at' => $adjustment->created_at?->toIso8601String(),
            'reversal_of_id' => $adjustment->reversal_of_id,
        ]));
        return $paginator;
    }

    public function audit(Business $business, int $perPage = 30): LengthAwarePaginator
    {
        $paginator = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->latest()->paginate(min(100, max(1, $perPage)));
        $paginator->setCollection($paginator->getCollection()->map(fn (CommercialAuditRecord $record): array => [
            'id' => $record->id, 'action' => $record->action, 'actor_id' => $record->actor_id,
            'reason' => $record->reason, 'reference' => $record->reference, 'auditable_id' => $record->auditable_id,
            'created_at' => $record->created_at?->toIso8601String(),
        ]));
        return $paginator;
    }

    private function businessSummary(Business $business): array
    {
        $entries = OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->get();
        $statements = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->get();
        return [
            'id' => $business->id, 'name' => $business->name, 'slug' => $business->slug,
            'billing_status' => $business->commercial_billing_status ?? 'active',
            'current_rate' => $this->currentRate($business),
            'billable_orders' => $entries->where('billing_status', OrderBillingEntry::STATUS_CHARGED)->count(),
            'eligible_order_value' => $this->money((int) $entries->where('billing_status', OrderBillingEntry::STATUS_CHARGED)->sum('eligible_value_minor'), $business->currency),
            'estimated_open_charges' => $this->money((int) $statements->where('statement_status', BusinessBillingStatement::STATUS_OPEN)->sum('final_payable_minor'), $business->currency),
            'finalized_payable' => $this->money((int) $statements->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->sum('final_payable_minor'), $business->currency),
            'collected' => $this->money((int) $statements->sum('settled_minor'), $business->currency),
            'outstanding' => $this->money((int) $statements->sum('outstanding_minor'), $business->currency),
        ];
    }

    private function currentRate(Business $business): ?array
    {
        $version = app(CommercialPricingVersionService::class)->resolve($business->id, Carbon::now($business->timezone ?: config('app.timezone', 'UTC')));
        return $version ? ['version' => $version->version, 'basis_points' => $version->rate_basis_points, 'percent' => $this->percent((int) $version->rate_basis_points)] : null;
    }

    private function money(int $minor, ?string $currency = 'PKR'): array
    {
        $currency = strtoupper($currency ?: 'PKR');
        return ['minor' => $minor, 'formatted' => ($currency === 'PKR' ? 'Rs. ' : $currency.' ').CommercialMoney::decimal(abs($minor)), 'currency' => $currency];
    }

    private function percent(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT).'%';
    }
}
