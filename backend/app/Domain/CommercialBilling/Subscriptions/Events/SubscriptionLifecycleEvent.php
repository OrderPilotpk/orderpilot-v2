<?php

namespace App\Domain\CommercialBilling\Subscriptions\Events;

use Carbon\CarbonImmutable;

/**
 * Raised by the subscription services AFTER their transaction commits (use DB::afterCommit) for every lifecycle fact that may need a
 * customer or SuperAdmin notice. The notification recorder listens; the services never write notifications themselves, so a failing
 * notice can never undo a financial change. `dedupeKey` is stable per logical fact (e.g. "invoice-issued:<invoice id>").
 */
final class SubscriptionLifecycleEvent
{
    public const INVOICE_ISSUED = 'subscription_invoice_issued';

    public const INVOICE_DUE_REMINDER = 'subscription_invoice_due_reminder';

    public const PAYMENT_SUBMITTED = 'subscription_payment_submitted';

    public const PAYMENT_VERIFIED = 'subscription_payment_verified';

    public const PAYMENT_REJECTED = 'subscription_payment_rejected';

    public const PAYMENT_REVERSED = 'subscription_payment_reversed';

    public const GRACE_STARTED = 'subscription_grace_started';

    public const EXPIRED = 'subscription_expired';

    public const REACTIVATED = 'subscription_reactivated';

    public const CANCELLED = 'subscription_cancelled';

    public const PLAN_CHANGE_SCHEDULED = 'subscription_plan_change_scheduled';

    public const PLAN_CHANGE_CANCELLED = 'subscription_plan_change_cancelled';

    /** SuperAdmin notice (Phase 4): a scheduled billing-model transition could not run and needs a decision. Entity id = the transition. */
    public const MODEL_TRANSITION_BLOCKED = 'billing_model_transition_blocked';

    /** Customer notice (QA-BILL-2): the restaurant's billing model was changed to PAYG / to monthly. Entity id = the executed transition. */
    public const MODEL_SWITCHED_TO_PAYG = 'billing_model_switched_to_payg';

    public const MODEL_SWITCHED_TO_MONTHLY = 'billing_model_switched_to_monthly';

    /** @param array<string, mixed> $facts ids and amounts only; never proof paths or secrets */
    public function __construct(
        public readonly string $kind,
        public readonly string $businessId,
        public readonly string $subscriptionId,
        public readonly string $entityId,
        public readonly string $dedupeKey,
        public readonly CarbonImmutable $occurredAt,
        public readonly array $facts = [],
    ) {}
}
