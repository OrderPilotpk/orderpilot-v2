<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class CommercialPricingVersionService
{
    public function __construct(private readonly CommercialAuditService $audit) {}

    /** @param array<string, mixed> $attributes */
    public function create(string $businessId, array $attributes, ?string $createdBy = null): BusinessBillingPricingVersion
    {
        $from = $attributes['effective_from'] instanceof CarbonInterface
            ? $attributes['effective_from']
            : now()->parse((string) ($attributes['effective_from'] ?? ''));
        $until = !empty($attributes['effective_until'])
            ? ($attributes['effective_until'] instanceof CarbonInterface ? $attributes['effective_until'] : now()->parse((string) $attributes['effective_until']))
            : null;
        if ($until && $until->lessThanOrEqualTo($from)) {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_PERIOD_INVALID: effective_until must be after effective_from.');
        }

        $rate = (int) ($attributes['rate_basis_points'] ?? -1);
        if ($rate < 0 || $rate > 10000) {
            throw new InvalidArgumentException('COMMERCIAL_RATE_INVALID: Rate must be between 0 and 10000 basis points.');
        }
        $sources = array_values(array_unique(array_map('strval', $attributes['billable_sources'] ?? [])));
        $components = array_values(array_unique(array_map('strval', $attributes['eligible_value_components'] ?? [])));
        if ($sources === [] || $components === []) {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Billable sources and eligible value components are required.');
        }
        $minimumFee = $attributes['minimum_fee_minor'] ?? null;
        $maximumFee = $attributes['maximum_fee_minor'] ?? null;
        if (($minimumFee !== null && (int) $minimumFee < 0)
            || ($maximumFee !== null && (int) $maximumFee < 0)
            || ($minimumFee !== null && $maximumFee !== null && (int) $maximumFee < (int) $minimumFee)) {
            throw new InvalidArgumentException('COMMERCIAL_FEE_BOUNDS_INVALID: Fee bounds must be non-negative and ordered.');
        }
        if (!preg_match('/^[A-Z]{3}$/', strtoupper((string) ($attributes['currency'] ?? '')))) {
            throw new InvalidArgumentException('COMMERCIAL_CURRENCY_INVALID: A three-letter currency is required.');
        }
        if (!in_array(($attributes['discount_treatment'] ?? ''), ['before_discount', 'after_discount'], true)) {
            throw new InvalidArgumentException('COMMERCIAL_DISCOUNT_POLICY_INVALID: Discount treatment is unsupported.');
        }

        return DB::transaction(function () use ($businessId, $attributes, $createdBy, $from, $until, $rate, $sources, $components, $minimumFee, $maximumFee): BusinessBillingPricingVersion {
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $overlap = BusinessBillingPricingVersion::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('effective_from', '<', $until ?: '9999-12-31 23:59:59')
                ->where(function ($query) use ($from) {
                    $query->whereNull('effective_until')->orWhere('effective_until', '>', $from);
                })
                ->exists();
            if ($overlap) {
                throw new LogicException('COMMERCIAL_PRICING_OVERLAP: Effective pricing periods cannot overlap for a business.');
            }

            $version = (int) (BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $businessId)->max('version') ?? 0) + 1;
            $version = BusinessBillingPricingVersion::create([
                'business_id' => $businessId,
                'billing_model' => (string) ($attributes['billing_model'] ?? 'percentage'),
                'rate_basis_points' => $rate,
                'minimum_fee_minor' => $minimumFee,
                'maximum_fee_minor' => $maximumFee,
                'billable_sources' => $sources,
                'eligible_value_components' => $components,
                'discount_treatment' => $attributes['discount_treatment'],
                'charge_trigger' => (string) ($attributes['charge_trigger'] ?? 'completed'),
                'billing_cycle' => (string) ($attributes['billing_cycle'] ?? 'per_order'),
                'currency' => strtoupper((string) ($attributes['currency'] ?? '')),
                'effective_from' => $from,
                'effective_until' => $until,
                'version' => $version,
                'created_by' => $createdBy,
            ]);
            $this->audit->record($businessId, 'pricing_version_created', $version, 'user', $createdBy, null, null, null, [
                'version' => $version->version,
                'rate_basis_points' => $version->rate_basis_points,
                'currency' => $version->currency,
            ]);

            return $version;
        });
    }

    public function resolve(string $businessId, CarbonInterface $at): ?BusinessBillingPricingVersion
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('effective_from', '<=', $at)
            ->where(function ($query) use ($at) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $at);
            })
            ->orderByDesc('version')
            ->first();
    }
}
