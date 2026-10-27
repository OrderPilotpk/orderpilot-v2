<?php

namespace App\Domain\SubscriptionBilling;

final class MonthlyBillingStatusDto
{
    public const STATE_FREE_TRIAL = 'FREE_TRIAL';
    public const STATE_UPCOMING = 'UPCOMING';
    public const STATE_DUE = 'DUE';
    public const STATE_OVERDUE = 'OVERDUE';
    public const STATE_AWAITING_VERIFICATION = 'AWAITING_VERIFICATION';
    public const STATE_PAID = 'PAID';
    public const STATE_RESTRICTED = 'RESTRICTED';

    /**
     * @param array<string, mixed> $breakdown
     * @param array<string, mixed>|null $currentInvoice
     * @param array<string, mixed>|null $pendingPayment
     */
    public function __construct(
        public readonly string $state,
        public readonly string $stateLabel,
        public readonly bool $isRestricted,
        public readonly int $billedMinor,
        public readonly int $collectedMinor,
        public readonly int $outstandingMinor,
        public readonly int $dueTodayMinor,
        public readonly int $upcomingMinor,
        public readonly string $currency,
        public readonly ?string $paidThroughAt,
        public readonly ?string $nextPaymentDueAt,
        public readonly ?string $trialEndsAt,
        public readonly array $breakdown,
        public readonly ?array $currentInvoice = null,
        public readonly ?array $pendingPayment = null,
        public readonly ?string $policyVersion = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'state_label' => $this->stateLabel,
            'is_restricted' => $this->isRestricted,
            'billed_minor' => $this->billedMinor,
            'collected_minor' => $this->collectedMinor,
            'outstanding_minor' => $this->outstandingMinor,
            'due_today_minor' => $this->dueTodayMinor,
            'upcoming_minor' => $this->upcomingMinor,
            'currency' => $this->currency,
            'paid_through_at' => $this->paidThroughAt,
            'next_payment_due_at' => $this->nextPaymentDueAt,
            'trial_ends_at' => $this->trialEndsAt,
            'breakdown' => $this->breakdown,
            'current_invoice' => $this->currentInvoice,
            'pending_payment' => $this->pendingPayment,
            'policy_version' => $this->policyVersion,
        ];
    }
}
