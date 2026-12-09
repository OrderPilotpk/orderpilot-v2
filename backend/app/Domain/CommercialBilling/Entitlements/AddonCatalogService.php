<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Models\AddonCatalogVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The add-on catalog (Phase 6, contract E-5): append-only versions of each SKU's terms. Nothing is seeded and no SKU, price or
 * renewal period is assumed: they await product approval (§15.4).
 *
 * A SKU is SELLABLE only when (a) paid add-on purchases are enabled (COMMERCIAL_ADDON_PURCHASES_ENABLED) and (b) its latest
 * version is `approved`, in effect, priced (> 0 paisa) and has a renewal period. Only a sellable SKU turns the features it
 * covers from core into add-on features; otherwise they stay core, so nobody loses a feature they cannot buy.
 */
final class AddonCatalogService
{
    public function purchasesEnabled(): bool
    {
        return (bool) config('commercial_billing.addon_purchases_enabled', false);
    }

    /**
     * Records the next version of a SKU's terms. SuperAdmin only. A draft may be incomplete; an approved version must carry
     * a price, a renewal period, an effective time and the product approval reference.
     *
     * @param  list<string>  $features
     *
     * @throws InvalidArgumentException
     */
    public function recordVersion(string $sku, string $name, array $features, ?int $priceMinor, ?int $periodDays, string $status, ?CarbonInterface $effectiveFrom, ?string $approvalReference, ?string $notes, string $actorId): AddonCatalogVersion
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new InvalidArgumentException('ADDON_CATALOG_FORBIDDEN: Only a SuperAdmin can record add-on terms.');
        }
        if (! preg_match('/^[a-z0-9_]{3,64}$/', $sku)) {
            throw new InvalidArgumentException('ADDON_CATALOG_SKU_INVALID: A SKU is 3 to 64 lowercase letters, digits or underscores.');
        }
        $name = trim($name);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('ADDON_CATALOG_NAME_REQUIRED: A name of 3 to 120 characters is required.');
        }
        $features = array_values(array_unique($features));
        if ($features === [] || array_filter($features, fn ($f) => ! is_string($f) || ! FeatureCatalog::isAddonCandidate($f)) !== []) {
            throw new InvalidArgumentException('ADDON_CATALOG_FEATURES_INVALID: An add-on covers only implemented add-on candidate features ('.implode(', ', array_keys(array_filter(FeatureCatalog::FEATURES, fn ($d) => $d['tier'] === FeatureCatalog::TIER_ADDON_CANDIDATE))).').');
        }
        if (! in_array($status, AddonCatalogVersion::STATUSES, true)) {
            throw new InvalidArgumentException('ADDON_CATALOG_STATUS_INVALID: Status must be draft, approved or retired.');
        }
        if ($priceMinor !== null && $priceMinor <= 0) {
            throw new InvalidArgumentException('ADDON_CATALOG_PRICE_INVALID: A price is a positive whole number of paisa.');
        }
        if ($periodDays !== null && ($periodDays < 1 || $periodDays > 366)) {
            throw new InvalidArgumentException('ADDON_CATALOG_PERIOD_INVALID: A renewal period is 1 to 366 days.');
        }
        $approvalReference = $approvalReference === null ? null : trim($approvalReference);
        if ($status === AddonCatalogVersion::STATUS_APPROVED
            && ($priceMinor === null || $periodDays === null || $effectiveFrom === null || $approvalReference === null || mb_strlen($approvalReference) < 3)) {
            throw new InvalidArgumentException('ADDON_CATALOG_APPROVAL_INCOMPLETE: An approved add-on needs a price, a renewal period, an effective time and the product approval reference.');
        }

        try {
            return DB::transaction(function () use ($sku, $name, $features, $priceMinor, $periodDays, $status, $effectiveFrom, $approvalReference, $notes, $actorId): AddonCatalogVersion {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['addon_catalog:'.$sku]);
                }
                $next = (int) AddonCatalogVersion::query()->where('sku', $sku)->max('version') + 1;

                return AddonCatalogVersion::query()->create([
                    'sku' => $sku, 'version' => $next, 'name' => $name, 'features' => $features, 'price_minor' => $priceMinor, 'currency' => 'PKR',
                    'period_days' => $periodDays, 'status' => $status, 'effective_from' => $effectiveFrom ? CarbonImmutable::instance($effectiveFrom)->utc() : null,
                    'approval_reference' => $approvalReference, 'notes' => $notes, 'recorded_by_id' => $actorId, 'created_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new InvalidArgumentException('ADDON_CATALOG_CONFLICT: Another version of this SKU was recorded at the same time; try again.');
            }

            throw $exception;
        }
    }

    /** The latest version of every SKU. @return Collection<int, AddonCatalogVersion> */
    public function current(): Collection
    {
        return EntitlementSnapshot::remember('addon-catalog-current', fn () => AddonCatalogVersion::query()->orderBy('sku')->orderByDesc('version')->get()->unique('sku')->values());
    }

    /** The SKU's terms if it can be sold now (see the class comment), else null. */
    public function sellable(string $sku, ?CarbonInterface $at = null): ?AddonCatalogVersion
    {
        if (! $this->purchasesEnabled()) {
            return null;
        }
        $latest = AddonCatalogVersion::query()->where('sku', $sku)->orderByDesc('version')->first();

        return $latest && $this->isSellable($latest, $at) ? $latest : null;
    }

    /** The sellable SKU that covers a feature now, or null (then the feature stays core). */
    public function sellableFor(string $feature, ?CarbonInterface $at = null): ?AddonCatalogVersion
    {
        if (! $this->purchasesEnabled() || ! FeatureCatalog::isAddonCandidate($feature)) {
            return null;
        }

        return $this->current()->first(fn (AddonCatalogVersion $v) => in_array($feature, (array) $v->features, true) && $this->isSellable($v, $at));
    }

    private function isSellable(AddonCatalogVersion $version, ?CarbonInterface $at): bool
    {
        $at = CarbonImmutable::instance($at ?? now());

        return $version->status === AddonCatalogVersion::STATUS_APPROVED && $version->effective_from !== null && ! $version->effective_from->greaterThan($at)
            && (int) $version->price_minor > 0 && (int) $version->period_days > 0;
    }
}
