<?php

namespace App\Domain\CommercialBilling;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\BusinessCommercialModel;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\WalletReservation;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Log;

/**
 * Decides which commercial model an ORDER belongs to, from the order itself, never from what the restaurant is today.
 *
 *   1. The order's own pin (restaurant_orders.commercial_model), written at creation, is authoritative.
 *   2. An unpinned (older) order is decided by its own financial records: a wallet reservation or wallet transaction, or a
 *      wallet-collection exclusion on its fee record, means payg; a fee record that sits on a weekly statement means weekly; a
 *      "subscription_billing" exclusion means monthly.
 *   3. With no such record, the model that was in force when the order was created (the history, then the prepaid row).
 *
 * Contradictory evidence of ANY kind (two models' records on one order, or a pin that disagrees with the records) makes the order
 * ambiguous: it is reported, and every automatic path refuses to treat it. Missing or invalid data never produces a charging model.
 */
final class OrderCommercialModelResolver
{
    public const BASIS_PIN = 'pin';

    public const BASIS_EVIDENCE = 'evidence';

    public const BASIS_HISTORY = 'history';

    public const BASIS_AMBIGUOUS = 'ambiguous';

    public const BASIS_UNRESOLVABLE = 'unresolvable';

    private const PAYG_EXCLUSIONS = ['prepaid_source_free', 'wallet_hold_closed', 'wallet_hold_missing'];

    public function __construct(private readonly BillingModeService $modes) {}

    /**
     * @return array{model: ?string, basis: string, evidence: array<string, list<string>>, reason: ?string}
     */
    public function resolve(RestaurantOrder $order): array
    {
        $evidence = $this->evidence($order);
        $models = array_keys(array_filter($evidence, fn (array $signals) => $signals !== []));
        $pin = $order->getRawOriginal('commercial_model');
        $pin = is_string($pin) && $pin !== '' ? $pin : null;

        if ($pin !== null && ! in_array($pin, BusinessCommercialModel::MODELS, true)) {
            return $this->result(null, self::BASIS_UNRESOLVABLE, $evidence, 'The order carries an unknown commercial model.');
        }
        if (count($models) > 1) {
            return $this->result(null, self::BASIS_AMBIGUOUS, $evidence, 'The order has financial records of more than one commercial model.');
        }
        if ($pin !== null) {
            if ($models !== [] && $models[0] !== $pin) {
                return $this->result(null, self::BASIS_AMBIGUOUS, $evidence, 'The order\'s financial records disagree with its commercial model.');
            }

            return $this->result($pin, self::BASIS_PIN, $evidence);
        }
        if ($models !== []) {
            return $this->result($models[0], self::BASIS_EVIDENCE, $evidence);
        }

        $created = $order->created_at;
        if ($created === null) {
            return $this->result(null, self::BASIS_UNRESOLVABLE, $evidence, 'The order has no creation time.');
        }
        try {
            return $this->result($this->modes->modelFor((string) $order->business_id, $created), self::BASIS_HISTORY, $evidence);
        } catch (CommercialModelUnresolvableException $exception) {
            return $this->result(null, self::BASIS_UNRESOLVABLE, $evidence, $exception->getMessage());
        }
    }

    /** The order's model, or null when it is ambiguous or unresolvable (logged). A null model must never be charged or settled. */
    public function modelFor(RestaurantOrder $order): ?string
    {
        $result = $this->resolve($order);
        if ($result['model'] === null) {
            Log::critical('Order commercial model is not resolvable; no billing treatment is applied.', [
                'order_id' => $order->id, 'business_id' => $order->business_id, 'basis' => $result['basis'], 'reason' => $result['reason'],
            ]);
        }

        return $result['model'];
    }

    public function isPayg(RestaurantOrder $order): bool
    {
        return $this->modelFor($order) === BusinessCommercialModel::MODEL_PAYG;
    }

    public function isMonthly(RestaurantOrder $order): bool
    {
        return $this->modelFor($order) === BusinessCommercialModel::MODEL_MONTHLY;
    }

    public function isLegacyWeekly(RestaurantOrder $order): bool
    {
        return $this->modelFor($order) === BusinessCommercialModel::MODEL_LEGACY_WEEKLY;
    }

    /** @return array<string, list<string>> signals found per model */
    private function evidence(RestaurantOrder $order): array
    {
        $evidence = [BusinessCommercialModel::MODEL_PAYG => [], BusinessCommercialModel::MODEL_LEGACY_WEEKLY => [], BusinessCommercialModel::MODEL_MONTHLY => []];
        $business = (string) $order->business_id;
        $orderId = (string) $order->id;

        if (WalletReservation::withoutGlobalScopes()->where('business_id', $business)->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', $orderId)->exists()) {
            $evidence[BusinessCommercialModel::MODEL_PAYG][] = 'wallet_reservation';
        }
        if (WalletTransaction::withoutGlobalScopes()->where('business_id', $business)->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', $orderId)->exists()) {
            $evidence[BusinessCommercialModel::MODEL_PAYG][] = 'wallet_transaction';
        }

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business)->where('restaurant_order_id', $orderId)->first();
        if ($entry !== null) {
            if (in_array($entry->exclusion_reason, self::PAYG_EXCLUSIONS, true)) {
                $evidence[BusinessCommercialModel::MODEL_PAYG][] = 'entry_'.$entry->exclusion_reason;
            }
            if ($entry->exclusion_reason === 'subscription_billing') {
                $evidence[BusinessCommercialModel::MODEL_MONTHLY][] = 'entry_subscription_billing';
            }
            if ($entry->statementItem()->withoutGlobalScopes()->exists()) {
                $evidence[BusinessCommercialModel::MODEL_LEGACY_WEEKLY][] = 'statement_item';
            }
        }

        return $evidence;
    }

    private function result(?string $model, string $basis, array $evidence, ?string $reason = null): array
    {
        return ['model' => $model, 'basis' => $basis, 'evidence' => $evidence, 'reason' => $reason];
    }
}
