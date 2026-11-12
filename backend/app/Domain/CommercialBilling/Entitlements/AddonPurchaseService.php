<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Paid add-on purchase and renewal accounting (Phase 6, contract E-6..E-9). DISABLED: every call is refused with
 * ADDON_PURCHASES_DISABLED until COMMERCIAL_ADDON_PURCHASES_ENABLED is explicitly authorized, and even then only an approved,
 * priced, effective catalog version can be bought (AddonCatalogService::sellable).
 *
 * One call = one paid period:
 *  - integer paisa: the price of the pinned catalog version, debited from the wallet as a hold and its settlement
 *    (WalletService, under the wallet row lock; refused when available funds are below the exact price — W-5b);
 *  - idempotency: (business, idempotency key) is unique. A repeat with the same key returns the original period, unchanged;
 *  - serialization: purchases and renewals of one restaurant are serialized by a business row lock, so periods never
 *    overlap and a wallet is never debited twice for one period;
 *  - periods: a purchase starts now if nothing of that SKU is active, else it is a renewal starting at the current period's
 *    end (contiguous; unique per business, SKU and start);
 *  - immutable audit: business_addon_purchases rows are never updated or deleted, and each names its wallet transaction.
 *  - no purchase during the free trial (ADDON_TRIAL_ACTIVE): no advance-purchase contract is approved.
 * Trial, core features and Meta usage never reach this service, so they never debit a wallet. No automatic renewal exists.
 */
final class AddonPurchaseService
{
    public function __construct(
        private readonly AddonCatalogService $catalog,
        private readonly WalletService $wallet,
        private readonly BusinessAccessPolicy $policy,
    ) {}

    /**
     * @return array{purchase: BusinessAddonPurchase, replayed: bool}
     *
     * @throws InvalidArgumentException
     */
    public function purchase(string $businessId, string $sku, string $idempotencyKey, ?string $actorId): array
    {
        if (! $this->catalog->purchasesEnabled()) {
            throw new InvalidArgumentException('ADDON_PURCHASES_DISABLED: Paid add-ons are not available yet.');
        }
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 191) {
            throw new InvalidArgumentException('ADDON_IDEMPOTENCY_KEY_REQUIRED: An idempotency key of 1 to 191 characters is required.');
        }

        try {
            return DB::transaction(function () use ($businessId, $sku, $idempotencyKey, $actorId): array {
                $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail(); // serializes this restaurant
                $existing = BusinessAddonPurchase::query()->where('business_id', $businessId)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->sku !== $sku) {
                        throw new InvalidArgumentException('ADDON_IDEMPOTENCY_KEY_REUSED: This idempotency key was used for another add-on.');
                    }

                    return ['purchase' => $existing, 'replayed' => true];
                }
                if (! $this->policy->isOperational($business) || ! $this->policy->isPrepaid($business)) {
                    throw new InvalidArgumentException('ADDON_NOT_ELIGIBLE: Add-ons are for approved, active pay-as-you-go restaurants.');
                }
                $terms = $this->catalog->sellable($sku);
                if ($terms === null) {
                    throw new InvalidArgumentException('ADDON_NOT_PURCHASABLE: This add-on cannot be bought now.');
                }
                // No advance-purchase contract is approved: while the free trial covers the add-on's features (every feature of a
                // sellable SKU is a trial entitlement during the trial), a paid purchase is refused. Nothing is held or debited and
                // the trial dates are not touched. What a purchase made before the trial ends would mean is not decided.
                if ($business->isTrialActive()) {
                    throw new InvalidArgumentException('ADDON_TRIAL_ACTIVE: Your free trial already includes this add-on. It can be bought after the trial ends.');
                }

                $now = CarbonImmutable::now()->startOfSecond();
                $current = BusinessAddonPurchase::query()->where('business_id', $businessId)->where('sku', $sku)
                    ->where('period_ends_at', '>', $now)->orderByDesc('period_ends_at')->first();
                $start = $current ? CarbonImmutable::instance($current->period_ends_at) : $now;
                $id = (string) Str::uuid();
                $source = $id;
                $key = 'addon:'.$businessId.':'.$idempotencyKey;
                $amount = (int) $terms->price_minor;

                $this->wallet->reserve($businessId, $amount, WalletService::SOURCE_ADDON, $source, $key.':hold');
                $debit = $this->wallet->settle($businessId, WalletService::SOURCE_ADDON, $source, $amount, $key.':debit');

                $purchase = BusinessAddonPurchase::query()->create([
                    'id' => $id, 'business_id' => $businessId, 'sku' => $sku, 'catalog_version_id' => (string) $terms->id,
                    'kind' => $current ? BusinessAddonPurchase::KIND_RENEWAL : BusinessAddonPurchase::KIND_PURCHASE,
                    'amount_minor' => $amount, 'currency' => (string) $terms->currency,
                    'period_starts_at' => $start, 'period_ends_at' => $start->addDays((int) $terms->period_days),
                    'idempotency_key' => $idempotencyKey, 'wallet_transaction_id' => (string) $debit['transaction']->id,
                    'actor_id' => $actorId, 'created_at' => now(),
                ]);

                return ['purchase' => $purchase, 'replayed' => false];
            });
        } catch (WalletInsufficientFundsException) {
            throw new InvalidArgumentException('ADDON_INSUFFICIENT_FUNDS: Available wallet funds are below the add-on price.');
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new InvalidArgumentException('ADDON_PURCHASE_CONFLICT: Another purchase of this add-on was recorded at the same time; try again.');
            }

            throw $exception;
        }
    }
}
