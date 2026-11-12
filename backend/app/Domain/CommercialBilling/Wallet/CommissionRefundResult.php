<?php

namespace App\Domain\CommercialBilling\Wallet;

final class CommissionRefundResult
{
    /** @param  array{currency: string, balance_minor: int, reserved_minor: int, available_minor: int}  $wallet */
    public function __construct(
        public readonly string $businessId,
        public readonly string $orderId,
        public readonly string $reversalTransactionId,
        public readonly int $refundedMinor,
        public readonly string $reasonCode,
        public readonly bool $replayed,
        public readonly array $wallet,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'business_id' => $this->businessId, 'order_id' => $this->orderId, 'reversal_transaction_id' => $this->reversalTransactionId,
            'refunded_minor' => $this->refundedMinor, 'reason_code' => $this->reasonCode, 'replayed' => $this->replayed, 'wallet' => $this->wallet,
        ];
    }
}
