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
        if (!self::canTransition($from, $to)) {
            throw new InvalidArgumentException(
                "INVALID_ORDER_STATUS_TRANSITION: Order status cannot change from '{$from}' to '{$to}'."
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
    }

    public static function statusAfterPaymentVerification(string $status): ?string
    {
        if (in_array($status, ['pending', 'new'], true)) {
            return 'confirmed';
        }

        return null;
    }
}
