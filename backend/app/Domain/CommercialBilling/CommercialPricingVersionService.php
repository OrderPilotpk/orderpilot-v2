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
        $normalized = $this->normalize($attributes);

        return DB::transaction(function () use ($businessId, $normalized, $createdBy): BusinessBillingPricingVersion {
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            ['from' => $from, 'until' => $until] = $normalized;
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

            $version = $this->persist($businessId, $normalized, $createdBy);
            $this->audit->record($businessId, 'pricing_version_created', $version, 'user', $createdBy, null, null, null, [
                'version' => $version->version,
                'rate_basis_points' => $version->rate_basis_points,
                'currency' => $version->currency,
            ]);

            return $version;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function supersede(string $businessId, array $attributes, string $reason, ?string $createdBy = null, bool $boundedByNext = false): BusinessBillingPricingVersion
    {
        $normalized = $this->normalize(array_merge($attributes, ['effective_until' => null]));

        return DB::transaction(function () use ($businessId, $normalized, $reason, $createdBy, $boundedByNext): BusinessBillingPricingVersion {
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $versions = BusinessBillingPricingVersion::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->orderBy('effective_from')
                ->lockForUpdate()
                ->get();
            $current = $versions->first(fn (BusinessBillingPricingVersion $version): bool => $version->effective_from->lessThan($normalized['from'])
                && ($version->effective_until === null || $version->effective_until->greaterThan($normalized['from']))
            );
            if ($current === null) {
                throw new LogicException('COMMERCIAL_PRICING_NOT_SUPERSEDABLE: The effective timestamp must fall inside an existing pricing period.');
            }
            if ($normalized['from']->lessThanOrEqualTo($current->effective_from)) {
                throw new InvalidArgumentException('COMMERCIAL_PRICING_PERIOD_INVALID: The new effective timestamp must be after the current version start.');
            }
            $later = $versions->filter(fn (BusinessBillingPricingVersion $version): bool => $version->id !== $current->id && $version->effective_from->greaterThanOrEqualTo($normalized['from']))
                ->sortBy('effective_from')->first();
            if ($later !== null) {
                if (! $boundedByNext) {
                    throw new LogicException('COMMERCIAL_PRICING_FUTURE_VERSION_EXISTS: Remove or reschedule the existing future version before changing pricing.');
                }
                // The new version fills only the time before the later (scheduled) version, which is left exactly as it is.
                if ($later->effective_from->lessThanOrEqualTo($normalized['from'])) {
                    throw new LogicException('COMMERCIAL_PRICING_NO_ROOM: A later scheduled version starts at or before the new effective time.');
                }
                $normalized['until'] = $later->effective_from;
            }

            $old = ['id' => $current->id, 'version' => $current->version, 'rate_basis_points' => $current->rate_basis_points, 'effective_until' => $current->effective_until?->toIso8601String()];
            // Period boundaries may be closed; historical calculation fields are never changed.
            $current->forceFill(['effective_until' => $normalized['from']])->save();
            $new = $this->persist($businessId, $normalized, $createdBy);
            $this->audit->record($businessId, 'pricing_changed', $new, 'user', $createdBy, $reason, null, $old, [
                'id' => $new->id,
                'version' => $new->version,
                'rate_basis_points' => $new->rate_basis_points,
                'effective_from' => $new->effective_from?->toIso8601String(),
                'superseded_version_id' => $current->id,
            ]);

            return $new;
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

    /** @param array<string, mixed> $attributes @return array<string, mixed> */
    private function normalize(array $attributes): array
    {
        $from = $attributes['effective_from'] instanceof CarbonInterface
            ? $attributes['effective_from']
            : now()->parse((string) ($attributes['effective_from'] ?? ''));
        $until = ! empty($attributes['effective_until'])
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
        // A PAYG version may charge no channel at all (the SuperAdmin switched every channel off); every other price needs one.
        $noChannelAllowed = str_starts_with((string) ($attributes['pricing_source'] ?? ''), 'payg_');
        if (($sources === [] && ! $noChannelAllowed) || $components === [] || array_diff($components, ['items', 'delivery', 'total']) !== []) {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Use only supported items, delivery, or total value components.');
        }
        if (in_array('total', $components, true) && count($components) > 1) {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Total cannot be combined with items or delivery.');
        }
        $minimumFee = $attributes['minimum_fee_minor'] ?? null;
        $maximumFee = $attributes['maximum_fee_minor'] ?? null;
        if (($minimumFee !== null && (int) $minimumFee < 0) || ($maximumFee !== null && (int) $maximumFee < 0)
            || ($minimumFee !== null && $maximumFee !== null && (int) $maximumFee < (int) $minimumFee)) {
            throw new InvalidArgumentException('COMMERCIAL_FEE_BOUNDS_INVALID: Fee bounds must be non-negative and ordered.');
        }
        $currency = strtoupper((string) ($attributes['currency'] ?? ''));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('COMMERCIAL_CURRENCY_INVALID: A three-letter currency is required.');
        }
        if (! in_array(($attributes['discount_treatment'] ?? ''), ['before_discount', 'after_discount'], true)) {
            throw new InvalidArgumentException('COMMERCIAL_DISCOUNT_POLICY_INVALID: Discount treatment is unsupported.');
        }
        if (isset($attributes['billing_model']) && $attributes['billing_model'] !== 'percentage') {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Only percentage billing model is supported.');
        }
        if (isset($attributes['billing_cycle']) && $attributes['billing_cycle'] !== 'per_order') {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Only per_order billing cycle is supported.');
        }
        if (isset($attributes['charge_trigger']) && $attributes['charge_trigger'] !== 'completed') {
            throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Only completed charge trigger is supported.');
        }

        return compact('from', 'until', 'rate', 'sources', 'components', 'minimumFee', 'maximumFee', 'currency') + $attributes;
    }

    /** @param array<string, mixed> $attributes */
    private function persist(string $businessId, array $attributes, ?string $createdBy): BusinessBillingPricingVersion
    {
        $versionNumber = (int) (BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $businessId)->max('version') ?? 0) + 1;

        return BusinessBillingPricingVersion::create([
            'business_id' => $businessId,
            'billing_model' => (string) ($attributes['billing_model'] ?? 'percentage'),
            'rate_basis_points' => $attributes['rate'],
            'minimum_fee_minor' => $attributes['minimumFee'],
            'maximum_fee_minor' => $attributes['maximumFee'],
            'billable_sources' => $attributes['sources'],
            'eligible_value_components' => $attributes['components'],
            'discount_treatment' => $attributes['discount_treatment'],
            'charge_trigger' => (string) ($attributes['charge_trigger'] ?? 'completed'),
            'billing_cycle' => (string) ($attributes['billing_cycle'] ?? 'per_order'),
            'currency' => $attributes['currency'],
            'effective_from' => $attributes['from'],
            'effective_until' => $attributes['until'],
            'version' => $versionNumber,
            'created_by' => $createdBy,
            'pricing_source' => $attributes['pricing_source'] ?? null,
            'payg_settings_version_id' => $attributes['payg_settings_version_id'] ?? null,
        ]);
    }
}
