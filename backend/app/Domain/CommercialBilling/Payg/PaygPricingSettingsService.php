<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialPlatformPolicyAuditService;
use App\Models\BusinessBillingPricingVersion;
use App\Models\PaygPricingSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The SuperAdmin's global prepaid pay-as-you-go terms: commission, the most one order can cost, and the smallest wallet
 * top-up. Every change is a new immutable version with a reason and an effective time; nothing earlier is touched, so wallet
 * transactions, orders already accepted and top-up claims already submitted keep what they were priced with.
 *
 * Restaurants pick the terms up through PaygPricingResolver, on their own per-restaurant pricing versions (the same engine
 * that prices everything else). The free trial stays at 0%, and a price a SuperAdmin set by hand for one restaurant is never
 * overwritten. Which channels are charged (PaygChannels: WhatsApp, web menu, dine-in) and whether the commission is taken before
 * or after deals and discounts are part of the same versioned terms; the launch default is WhatsApp only, after discounts.
 */
final class PaygPricingSettingsService
{
    /** The original basis: items + delivery, after discount. Every price built before Phase 3 keeps it. */
    public const LAUNCH_ELIGIBLE_COMPONENTS = ['items', 'delivery'];

    /** Phase 3 basis (D2): the discounted items subtotal only; delivery, taxes and tips are not charged. */
    public const ITEMS_ONLY_COMPONENTS = ['items'];

    public const MAX_COMMISSION_BASIS_POINTS = 10000;

    public const MAX_FEE_MINOR_LIMIT = 10_000_000;

    public const MIN_TOPUP_MINOR_LOW = 100;

    public const MIN_TOPUP_MINOR_HIGH = 10_000_000;

    public const MAX_DAYS_AHEAD = 366;

    public function __construct(private readonly CommercialPlatformPolicyAuditService $audit) {}

    /** Whether the Phase 3 commission terms (5%, items only, no per-order maximum) are switched on. Off by default. */
    public function commissionV2Enabled(): bool
    {
        return (bool) config('commercial_billing.payg_commission_v2', false);
    }

    /**
     * The built-in terms, used while no SuperAdmin version exists: the Phase 3 terms when switched on, otherwise the original
     * launch terms. Either way their id is null, so a restaurant already priced from built-in terms keeps its price when the
     * switch changes (PaygPricingResolver refreshes a price only when a different SAVED version takes effect).
     */
    public function defaults(): PaygPricingTerms
    {
        $v2 = $this->commissionV2Enabled();
        $d = (array) config($v2 ? 'commercial_billing.payg_defaults' : 'commercial_billing.payg_launch_defaults', []);
        $cap = array_key_exists('max_fee_minor', $d) ? $d['max_fee_minor'] : ($v2 ? null : 7500);

        return new PaygPricingTerms(
            null, 0, (int) ($d['commission_basis_points'] ?? ($v2 ? 500 : 300)), $cap === null ? null : (int) $cap,
            (int) ($d['minimum_topup_minor'] ?? 50000), null,
            array_values((array) ($d['eligible_value_components'] ?? $this->componentsForNewTerms())),
        );
    }

    /** The order value newly saved terms charge on: items only once Phase 3 is switched on, the original basis before. */
    public function componentsForNewTerms(): array
    {
        return $this->commissionV2Enabled() ? self::ITEMS_ONLY_COMPONENTS : self::LAUNCH_ELIGIBLE_COMPONENTS;
    }

    /** The terms in force at a moment (default: now). */
    public function effectiveAt(?CarbonInterface $at = null): PaygPricingTerms
    {
        $row = PaygPricingSetting::query()
            ->where('effective_from', '<=', $at ?? now())
            ->orderByDesc('effective_from')->orderByDesc('version')
            ->first();

        return $row ? PaygPricingTerms::fromRow($row) : $this->defaults();
    }

    /**
     * What a SuperAdmin sees: the terms in force now, the next scheduled change if any, and the full history.
     *
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $now = now();
        $rows = PaygPricingSetting::query()->orderBy('effective_from')->orderBy('version')->get();
        $current = $this->effectiveAt($now);

        $history = $rows->map(function (PaygPricingSetting $row) use ($rows, $now): array {
            $inForceAtItsStart = $this->resolveAmong($rows, $row->effective_from);
            $inForceNow = $this->resolveAmong($rows, $now);
            $status = match (true) {
                $inForceNow?->id === $row->id => 'current',
                $row->effective_from->greaterThan($now) && $inForceAtItsStart?->id === $row->id => 'scheduled',
                $row->effective_from->greaterThan($now) => 'replaced',
                default => 'superseded',
            };

            return PaygPricingTerms::fromRow($row)->toArray() + [
                'status' => $status, 'reason' => $row->reason, 'created_by_id' => $row->created_by_id, 'created_at' => $row->created_at?->toIso8601String(),
            ];
        })->reverse()->values()->all();
        $history[] = $this->defaults()->toArray() + ['status' => $this->resolveAmong($rows, $now) === null ? 'current' : 'superseded', 'reason' => 'Approved launch defaults', 'created_by_id' => null, 'created_at' => null];

        $scheduled = collect($history)->first(fn (array $h) => $h['status'] === 'scheduled');

        return [
            'prepaid_billing_enabled' => (bool) config('commercial_billing.prepaid_enabled', false),
            'current' => $current->toArray(),
            'scheduled' => $scheduled,
            'defaults' => $this->defaults()->toArray(),
            'history' => $history,
            'commission_v2_enabled' => $this->commissionV2Enabled(),
            'fixed_rules' => [
                // The channels charged under the terms in force now (the SuperAdmin chooses them; they are not fixed).
                'billable_sources' => $current->billableChannels,
                'available_channels' => PaygChannels::available(),
                'discount_bases' => PaygChannels::discountBases(),
                'default_billable_channels' => PaygChannels::DEFAULT_BILLABLE,
                'default_discount_basis' => PaygChannels::DEFAULT_DISCOUNT_BASIS,
                'eligible_value_components_for_new_terms' => $this->componentsForNewTerms(),
                'trial_commission_basis_points' => 0,
                'charge_trigger' => 'completed',
            ],
            'limits' => [
                'commission_basis_points' => [0, self::MAX_COMMISSION_BASIS_POINTS],
                'max_fee_minor' => [1, self::MAX_FEE_MINOR_LIMIT], // or null: no per-order maximum
                'minimum_topup_minor' => [self::MIN_TOPUP_MINOR_LOW, self::MIN_TOPUP_MINOR_HIGH],
                'max_days_ahead' => self::MAX_DAYS_AHEAD,
            ],
        ];
    }

    /**
     * Creates the next version. `effective_from` defaults to now; it cannot be in the past (a few minutes of clock drift are
     * absorbed by treating it as now, so it can never precede the version in force) and cannot be more than a year ahead.
     *
     * `max_fee_minor` null means no per-order maximum. The new version charges on componentsForNewTerms().
     *
     * Restaurants on the global terms adopt a saved change at their next order (PaygPricingResolver). A change that would
     * move any of them to a different commission basis, or remove their per-order maximum, is refused unless
     * `$confirmedAffectedRestaurants` equals the number impactOf() reports at save time (PaygPricingImpactException). A stale
     * or blind confirmation therefore never passes. A change of rate or minimum top-up alone keeps the existing behaviour.
     *
     * @param  array{commission_basis_points: mixed, max_fee_minor: mixed, minimum_topup_minor: mixed}  $values
     */
    public function update(array $values, string $reason, string $actorId, ?CarbonInterface $effectiveFrom = null, ?int $confirmedAffectedRestaurants = null): PaygPricingSetting
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new CommercialAccountingException('PAYG_PRICING_FORBIDDEN: Only a SuperAdmin can change PAYG pricing.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('PAYG_PRICING_REASON_REQUIRED: A reason of 3 to 500 characters is required.');
        }
        $bp = $this->wholeNumber($values['commission_basis_points'] ?? null, 'commission_basis_points', 0, self::MAX_COMMISSION_BASIS_POINTS);
        $cap = ($values['max_fee_minor'] ?? null) === null ? null : $this->wholeNumber($values['max_fee_minor'], 'max_fee_minor', 1, self::MAX_FEE_MINOR_LIMIT);
        $components = $this->componentsForNewTerms();
        $min = $this->wholeNumber($values['minimum_topup_minor'] ?? null, 'minimum_topup_minor', self::MIN_TOPUP_MINOR_LOW, self::MIN_TOPUP_MINOR_HIGH);

        $now = now();
        $from = $effectiveFrom ?? $now;
        if ($from->lessThan($now->copy()->subMinutes(5))) {
            throw new InvalidArgumentException('PAYG_PRICING_EFFECTIVE_PAST: The effective time cannot be in the past.');
        }
        if ($from->lessThan($now)) {
            $from = $now->copy();
        }
        if ($from->greaterThan($now->copy()->addDays(self::MAX_DAYS_AHEAD))) {
            throw new InvalidArgumentException('PAYG_PRICING_EFFECTIVE_TOO_FAR: The effective time cannot be more than a year ahead.');
        }
        $before = $this->effectiveAt($from);
        // A change that does not mention the channels or the basis keeps what is in force (saving a new rate never resets them).
        $channels = array_key_exists('billable_channels', $values) ? $this->channelList($values['billable_channels']) : $before->billableChannels;
        $basis = array_key_exists('discount_basis', $values) ? $this->discountBasis($values['discount_basis']) : $before->discountBasis;
        if ($before->commissionBasisPoints === $bp && $before->maxFeeMinor === $cap && $before->minimumTopupMinor === $min && $before->eligibleComponents === $components
            && $before->billableChannels === $channels && $before->discountBasis === $basis) {
            throw new InvalidArgumentException('PAYG_PRICING_UNCHANGED: These are already the terms in force at that time.');
        }
        $impact = $this->impactOf($cap, $components, $from, $channels, $basis);
        if ($impact['requires_confirmation'] && $confirmedAffectedRestaurants !== $impact['affected_restaurants']) {
            throw new PaygPricingImpactException($impact);
        }

        try {
            return DB::transaction(function () use ($bp, $cap, $min, $components, $channels, $basis, $from, $reason, $actorId, $before, $now, $impact): PaygPricingSetting {
                $row = PaygPricingSetting::query()->create([
                    'version' => (int) PaygPricingSetting::query()->max('version') + 1,
                    'commission_basis_points' => $bp, 'max_fee_minor' => $cap, 'eligible_value_components' => $components, 'minimum_topup_minor' => $min,
                    'billable_channels' => $channels, 'discount_basis' => $basis,
                    'effective_from' => $from, 'reason' => $reason, 'created_by_id' => $actorId, 'created_at' => $now,
                ]);
                $this->audit->record('payg_pricing_changed', $reason, $actorId, $before->toArray(), PaygPricingTerms::fromRow($row)->toArray() + ['impact' => $impact]);

                return $row;
            });
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new CommercialAccountingException('PAYG_PRICING_CONFLICT: Another change was saved at the same moment. Reload and try again.');
            }

            throw $exception;
        }
    }

    /**
     * What saving terms with this cap, value basis, charged channels and discount basis would do to restaurants that follow the
     * global terms: those with a global price in force at, or starting after, $from. Overrides, trials and legacy prices never
     * follow the global terms and are never counted. Built-in terms never move a restaurant (they have no saved id), so only a
     * saved change can. A restaurant is counted when the set of channels it is charged on, or its discount basis, would differ
     * (null $channels / $basis: that dimension is not being changed).
     *
     * @param  list<string>  $components
     * @param  list<string>|null  $channels
     * @return array<string, mixed>
     */
    public function impactOf(?int $cap, array $components, CarbonInterface $from, ?array $channels = null, ?string $basis = null): array
    {
        $sorted = fn (?array $c): array => collect($c ?? self::LAUNCH_ELIGIBLE_COMPONENTS)->map(fn ($v) => (string) $v)->sort()->values()->all();
        $target = $sorted($components);
        $versions = BusinessBillingPricingVersion::withoutGlobalScopes()
            ->where('pricing_source', PaygPricingResolver::SOURCE_GLOBAL)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $from))
            ->get(['business_id', 'maximum_fee_minor', 'eligible_value_components', 'billable_sources', 'discount_treatment']);

        $basisChange = $versions->filter(fn ($v) => $sorted($v->eligible_value_components) !== $target)->pluck('business_id')->unique();
        $capRemoved = $cap === null ? $versions->filter(fn ($v) => $v->maximum_fee_minor !== null)->pluck('business_id')->unique() : collect();

        $targetChannels = $channels === null ? null : collect($channels)->map(fn ($v) => (string) $v)->sort()->values()->all();
        $channelChange = collect();
        $newlyCharged = [];
        $newlyFree = [];
        if ($targetChannels !== null) {
            $channelChange = $versions->filter(fn ($v) => $sorted((array) $v->billable_sources) !== $targetChannels)->pluck('business_id')->unique();
            foreach ($versions as $v) {
                $now = (array) $v->billable_sources;
                $newlyCharged = array_merge($newlyCharged, array_diff($targetChannels, $now));
                $newlyFree = array_merge($newlyFree, array_diff($now, $targetChannels));
            }
        }
        $discountChange = $basis === null
            ? collect()
            : $versions->filter(fn ($v) => (string) ($v->discount_treatment ?: PaygChannels::DEFAULT_DISCOUNT_BASIS) !== $basis)->pluck('business_id')->unique();

        $affected = $basisChange->merge($capRemoved)->merge($channelChange)->merge($discountChange)->unique()->count();

        return [
            'restaurants_on_global_terms' => $versions->pluck('business_id')->unique()->count(),
            'basis_change' => $basisChange->count(),
            'cap_removed' => $capRemoved->count(),
            'channel_change' => $channelChange->count(),
            'newly_charged_channels' => array_values(array_unique($newlyCharged)),
            'newly_free_channels' => array_values(array_unique($newlyFree)),
            'discount_basis_change' => $discountChange->count(),
            'affected_restaurants' => $affected,
            'requires_confirmation' => $affected > 0,
            'new_max_fee_minor' => $cap,
            'new_eligible_value_components' => $components,
            'new_billable_channels' => $channels,
            'new_discount_basis' => $basis,
        ];
    }

    /**
     * The impact of a proposed change, without saving anything (SuperAdmin preview before confirming). `billable_channels` and
     * `discount_basis` are optional: left out, that dimension is not part of the change.
     *
     * @param  array{max_fee_minor: mixed, billable_channels?: mixed, discount_basis?: mixed}  $values
     * @return array<string, mixed>
     */
    public function previewImpact(array $values, ?CarbonInterface $effectiveFrom = null): array
    {
        $cap = ($values['max_fee_minor'] ?? null) === null ? null : $this->wholeNumber($values['max_fee_minor'], 'max_fee_minor', 1, self::MAX_FEE_MINOR_LIMIT);
        $channels = array_key_exists('billable_channels', $values) ? $this->channelList($values['billable_channels']) : null;
        $basis = array_key_exists('discount_basis', $values) ? $this->discountBasis($values['discount_basis']) : null;

        return $this->impactOf($cap, $this->componentsForNewTerms(), $effectiveFrom ?? now(), $channels, $basis);
    }

    /**
     * A list of channel keys: only real channels (PaygChannels), no duplicates, stored in registry order. An empty list is
     * valid (nothing is charged).
     *
     * @return list<string>
     */
    private function channelList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('PAYG_PRICING_CHANNELS_INVALID: billable_channels must be a list of channel keys.');
        }
        foreach ($value as $key) {
            if (! is_string($key) || ! PaygChannels::isKnown($key)) {
                throw new InvalidArgumentException('PAYG_PRICING_CHANNELS_INVALID: Unknown channel. Choose from '.implode(', ', PaygChannels::keys()).'.');
            }
        }

        return PaygChannels::normalize($value);
    }

    private function discountBasis(mixed $value): string
    {
        if (! is_string($value) || ! in_array($value, PaygChannels::DISCOUNT_BASES, true)) {
            throw new InvalidArgumentException('PAYG_PRICING_DISCOUNT_BASIS_INVALID: discount_basis must be '.implode(' or ', PaygChannels::DISCOUNT_BASES).'.');
        }

        return $value;
    }

    /** @param Collection<int, PaygPricingSetting> $rows */
    private function resolveAmong(Collection $rows, CarbonInterface $at): ?PaygPricingSetting
    {
        return $rows->filter(fn (PaygPricingSetting $r) => $r->effective_from->lessThanOrEqualTo($at))
            ->sortBy([['effective_from', 'desc'], ['version', 'desc']])->first();
    }

    private function wholeNumber(mixed $value, string $field, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("PAYG_PRICING_VALUE_INVALID: {$field} must be a whole number from {$min} to {$max}.");
        }

        return $value;
    }
}
