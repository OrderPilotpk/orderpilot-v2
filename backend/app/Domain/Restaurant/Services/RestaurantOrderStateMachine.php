<?php

namespace App\Domain\Restaurant\Services;

use App\Models\RestaurantOrder;
use InvalidArgumentException;

class RestaurantOrderStateMachine
{
    private const TRANSITIONS = [
        'pending' => ['new', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled'],
        'new' => ['confirmed', 'preparing', 'ready', 'completed', 'cancelled'],
        'confirmed' => ['preparing', 'ready', 'completed', 'cancelled'],
        'preparing' => ['ready', 'completed', 'cancelled'],
        'ready' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    public static function transitions(): array
    {
        return self::TRANSITIONS;
    }

    public static function activeStatuses(): array
    {
        return ['pending', 'new', 'confirmed', 'preparing', 'ready'];
    }

    public static function isActive(string $status): bool
    {
        return in_array($status, self::activeStatuses(), true);
    }

    public static function isTerminal(string $status): bool
    {
        return in_array($status, ['completed', 'cancelled'], true);
    }

    public static function canTransition(string $from, string $to): bool
    {
        return $from === $to || in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function assertCanTransition(string $from, string $to): void
    {
        if (! self::canTransition($from, $to)) {
            throw new InvalidArgumentException(
                "INVALID_ORDER_STATUS_TRANSITION: Order status cannot change from '{$from}' to '{$to}'."
            );
        }
    }

    /**
     * Backend gate on status advancement for payment-sensitive orders.
     */
    public static function assertCanAdvanceStatus(RestaurantOrder $order, string $newStatus): void
    {
        if ($newStatus === 'cancelled' || $newStatus === $order->status) {
            return;
        }

        $isManualOnline = in_array(strtolower((string) $order->payment_method), ['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank', 'manual_online'], true);
        $isUnverified = in_array($order->payment_status, ['awaiting_receipt', 'verification_pending', 'rejected'], true);

        if ($isManualOnline && $isUnverified) {
            throw new InvalidArgumentException(
                "PAYMENT_UNVERIFIED_STATUS_ADVANCE_BLOCKED: Order payment is in '{$order->payment_status}' status. Manual online orders must be verified before advancing to '{$newStatus}'."
            );
        }

        if ($newStatus === 'completed'
            && self::isDineInCashOrder($order)
            && $order->payment_status !== 'paid'
        ) {
            throw new InvalidArgumentException(
                'DINE_IN_PAYMENT_REQUIRED: Cash must be marked paid before a dine-in order can be completed.'
            );
        }
    }

    public static function isDineInCashOrder(RestaurantOrder $order): bool
    {
        return strtolower((string) $order->fulfillment_type) === 'dine_in'
            && in_array(strtolower((string) $order->payment_method), ['cod', 'cash'], true);
    }

    public static function assertCashSettlementAllowed(RestaurantOrder $order): void
    {
        if ($order->status === 'cancelled') {
            throw new InvalidArgumentException(
                'CASH_SETTLEMENT_NOT_ALLOWED: A cancelled order cannot be marked paid.'
            );
        }

        if (! self::isDineInCashOrder($order)) {
            throw new InvalidArgumentException(
                'CASH_SETTLEMENT_NOT_ALLOWED: Cash settlement is only available for dine-in cash orders.'
            );
        }
    }

    public static function assertPaymentVerificationAllowed(RestaurantOrder $order): void
    {
        if (self::isTerminal((string) $order->status)) {
            throw new InvalidArgumentException(
                "PAYMENT_VERIFICATION_NOT_ALLOWED: Payment verification cannot mutate a {$order->status} order."
            );
        }

        if (strtolower((string) $order->payment_method) === 'cod') {
            throw new InvalidArgumentException(
                'PAYMENT_METHOD_NOT_MANUAL_ONLINE: COD orders do not use the manual online verification workflow.'
            );
        }

        if (in_array($order->payment_status, ['paid', 'verified'], true)) {
            throw new InvalidArgumentException(
                'PAYMENT_ALREADY_VERIFIED: This order payment has already been verified and marked as paid.'
            );
        }

        if ($order->payment_status === 'rejected') {
            throw new InvalidArgumentException(
                'PAYMENT_ALREADY_REJECTED: Cannot verify a payment that has already been rejected.'
            );
        }

        if ($order->payment_status === 'awaiting_receipt') {
            throw new InvalidArgumentException(
                'PAYMENT_VERIFICATION_NOT_ALLOWED: Cannot verify payment while awaiting receipt upload.'
            );
        }

        if ($order->payment_status !== 'verification_pending') {
            throw new InvalidArgumentException(
                'PAYMENT_VERIFICATION_NOT_ALLOWED: Only payments in verification_pending status can be verified.'
            );
        }
    }

    public static function assertPaymentRejectionAllowed(RestaurantOrder $order): void
    {
        if (self::isTerminal((string) $order->status)) {
            throw new InvalidArgumentException(
                "PAYMENT_REJECTION_NOT_ALLOWED: Payment rejection cannot mutate a {$order->status} order."
            );
        }

        if (in_array($order->payment_status, ['paid', 'verified'], true)) {
            throw new InvalidArgumentException(
                'PAYMENT_ALREADY_PAID: Cannot reject a payment that has already been verified and paid.'
            );
        }

        if ($order->payment_status === 'rejected') {
            throw new InvalidArgumentException(
                'PAYMENT_ALREADY_REJECTED: This payment has already been rejected.'
            );
        }

        if ($order->payment_status === 'awaiting_receipt') {
            throw new InvalidArgumentException(
                'PAYMENT_REJECTION_NOT_ALLOWED: Cannot reject payment while awaiting receipt upload.'
            );
        }

        if ($order->payment_status !== 'verification_pending') {
            throw new InvalidArgumentException(
                'PAYMENT_REJECTION_NOT_ALLOWED: Only payments in verification_pending status can be rejected.'
            );
        }
    }

    public static function statusAfterPaymentVerification(string $status): ?string
    {
        if (in_array($status, ['pending', 'new'], true)) {
            return 'confirmed';
        }

        return null;
    }
}
