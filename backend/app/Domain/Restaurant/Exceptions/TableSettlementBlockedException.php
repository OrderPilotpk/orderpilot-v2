<?php

namespace App\Domain\Restaurant\Exceptions;

use InvalidArgumentException;

/**
 * A table cannot be settled and closed yet. The message is a plain sentence for staff; the structured blockers travel next to it.
 */
final class TableSettlementBlockedException extends InvalidArgumentException
{
    /** @param  array<int, array<string, mixed>>  $blockers */
    public function __construct(public readonly array $blockers, string $message)
    {
        parent::__construct($message);
    }

    /** @param  array<int, array<string, mixed>>  $blockers */
    public static function forTable(string $tableNumber, array $blockers): self
    {
        $parts = array_map(fn (array $blocker) => self::describe($blocker), $blockers);
        $message = 'Table '.$tableNumber.' cannot be closed yet: '.implode('; ', array_unique($parts)).'.';

        return new self($blockers, $message);
    }

    /** @param  array<string, mixed>  $blocker */
    private static function describe(array $blocker): string
    {
        $order = ! empty($blocker['orderNumber']) ? (string) $blocker['orderNumber'] : 'an order';
        $code = (string) ($blocker['code'] ?? '');

        return match ($code) {
            'ORDER_STILL_NEW' => $order.' is new and not confirmed yet',
            'ORDER_STILL_PENDING' => $order.' is waiting to be confirmed',
            'ORDER_STILL_CONFIRMED' => $order.' is confirmed but not started in the kitchen',
            'ORDER_STILL_PREPARING' => $order.' is still preparing',
            'ACTIVE_ORDER_CHANGE_REQUEST' => $order.' has an open change request',
            'UNSUPPORTED_PAYMENT_METHOD' => $order.' was not paid at the table, so it cannot be settled here',
            'UNSUPPORTED_PAYMENT_STATUS' => $order.' has a payment that cannot be settled here',
            default => $order.' is not finished yet',
        };
    }
}
