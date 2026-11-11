<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialBillingReminderEvent;
use App\Models\CommercialPayment;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Str;

final class CommercialBillingReminderService
{
    public function __construct(
        private readonly CommercialPlatformPolicyService $policy,
    ) {}

    /**
     * Determines the highest current applicable reminder stage for a statement
     * based on the business's local calendar date.
     */
    public function determineEligibleStage(BusinessBillingStatement $statement, ?string $timezone, ?CarbonInterface $now = null): ?string
    {
        if ($statement->due_at === null || (int) $statement->outstanding_minor <= 0) {
            return null;
        }

        try {
            $tz = new DateTimeZone($timezone ?: 'UTC');
        } catch (\Throwable) {
            $tz = new DateTimeZone('UTC');
        }

        $now = $now ? Carbon::instance($now) : Carbon::now();
        $localDueDate = $statement->due_at->copy()->setTimezone($tz)->startOfDay();
        $localToday = $now->copy()->setTimezone($tz)->startOfDay();

        // 1. Escalation: 7 calendar days overdue onward
        if ($localToday->greaterThanOrEqualTo($localDueDate->copy()->addDays(7))) {
            return CommercialBillingReminderEvent::EVENT_OVERDUE_7;
        }

        // 2. Overdue: 3 calendar days overdue (days 3 through 6)
        if ($localToday->greaterThanOrEqualTo($localDueDate->copy()->addDays(3))) {
            return CommercialBillingReminderEvent::EVENT_OVERDUE_3;
        }

        // 3. Due today: due date
        if ($localToday->equalTo($localDueDate)) {
            return CommercialBillingReminderEvent::EVENT_DUE;
        }

        // 4. Pre-due: exactly 2 calendar days before due date
        if ($localToday->equalTo($localDueDate->copy()->subDays(2))) {
            return CommercialBillingReminderEvent::EVENT_PRE_DUE;
        }

        return null;
    }

    /**
     * Calculate pending-payment coverage at BUSINESS + CURRENCY level.
     *
     * @return array{state: string, pending_minor: int, outstanding_minor: int}
     */
    public function calculatePendingPaymentCoverage(string $businessId, string $currency): array
    {
        $currency = strtoupper(trim($currency));

        $businessOutstandingMinor = (int) BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('currency', $currency)
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('outstanding_minor', '>', 0)
            ->sum('outstanding_minor');

        $pendingPaymentMinor = (int) CommercialPayment::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('currency', $currency)
            ->where('status', CommercialPayment::STATUS_PENDING)
            ->sum('amount_minor');

        if ($pendingPaymentMinor === 0) {
            $state = 'none';
        } elseif ($pendingPaymentMinor < $businessOutstandingMinor) {
            $state = 'partial';
        } else {
            $state = 'full';
        }

        return [
            'state' => $state,
            'pending_minor' => $pendingPaymentMinor,
            'outstanding_minor' => $businessOutstandingMinor,
        ];
    }

    /**
     * Creates the bill_ready reminder event upon statement finalization.
     */
    public function createBillReadyEvent(BusinessBillingStatement $statement): ?CommercialBillingReminderEvent
    {
        if (! $this->policy->isRemindersEnabled()) {
            return null;
        }

        $existing = CommercialBillingReminderEvent::query()
            ->where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_BILL_READY)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $coverage = $this->calculatePendingPaymentCoverage($statement->business_id, $statement->currency);
        $coverageState = ($coverage['state'] === 'partial') ? CommercialBillingReminderEvent::COVERAGE_PARTIAL : CommercialBillingReminderEvent::COVERAGE_NONE;
        $pendingMinor = ($coverageState === CommercialBillingReminderEvent::COVERAGE_PARTIAL) ? $coverage['pending_minor'] : 0;

        $amountDueMinor = (int) ($statement->final_payable_minor ?? 0);

        $timezone = $statement->relationLoaded('business') && $statement->business
            ? $statement->business->timezone
            : Business::withoutGlobalScopes()->where('id', $statement->business_id)->value('timezone');

        return $this->createReminderEvent(
            businessId: $statement->business_id,
            statementId: $statement->id,
            statementNumber: (string) $statement->statement_number,
            eventType: CommercialBillingReminderEvent::EVENT_BILL_READY,
            currency: $statement->currency,
            amountDueMinor: $amountDueMinor,
            dueAt: $statement->due_at,
            coverageState: $coverageState,
            pendingPaymentMinor: $pendingMinor,
            timezone: $timezone,
        );
    }

    /**
     * Process scheduled reminders for a single business.
     *
     * @return array{processed: int, created: int, suppressed: int, skipped: int}
     */
    public function processBusinessReminders(Business $business, ?CarbonInterface $now = null): array
    {
        if (! $this->policy->isRemindersEnabled()) {
            return [
                'processed' => 0,
                'created' => 0,
                'suppressed' => 0,
                'skipped' => 0,
            ];
        }

        $now = $now ? Carbon::instance($now) : Carbon::now();
        $statements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('outstanding_minor', '>', 0)
            ->whereNotNull('due_at')
            ->orderBy('due_at', 'asc')
            ->get();

        $processed = 0;
        $created = 0;
        $suppressed = 0;
        $skipped = 0;

        /** @var array<string, array{state: string, pending_minor: int, outstanding_minor: int}> $coverageCache */
        $coverageCache = [];

        foreach ($statements as $statement) {
            $processed++;
            $currency = strtoupper((string) $statement->currency);

            if (! isset($coverageCache[$currency])) {
                $coverageCache[$currency] = $this->calculatePendingPaymentCoverage($business->id, $currency);
            }
            $coverage = $coverageCache[$currency];

            $stage = $this->determineEligibleStage($statement, $business->timezone, $now);
            if ($stage === null) {
                $skipped++;

                continue;
            }

            // Check dedupe: does event already exist for this statement + stage?
            $alreadyExists = CommercialBillingReminderEvent::query()
                ->where('business_billing_statement_id', $statement->id)
                ->where('event_type', $stage)
                ->exists();

            if ($alreadyExists) {
                $skipped++;

                continue;
            }

            // Full pending coverage suppresses aggressive unpaid reminders
            if ($coverage['state'] === 'full') {
                $suppressed++;

                continue;
            }

            $coverageState = ($coverage['state'] === 'partial')
                ? CommercialBillingReminderEvent::COVERAGE_PARTIAL
                : CommercialBillingReminderEvent::COVERAGE_NONE;

            $pendingMinor = ($coverageState === CommercialBillingReminderEvent::COVERAGE_PARTIAL)
                ? $coverage['pending_minor']
                : 0;

            $event = $this->createReminderEvent(
                businessId: $business->id,
                statementId: $statement->id,
                statementNumber: (string) $statement->statement_number,
                eventType: $stage,
                currency: $statement->currency,
                amountDueMinor: (int) $statement->outstanding_minor,
                dueAt: $statement->due_at,
                coverageState: $coverageState,
                pendingPaymentMinor: $pendingMinor,
                now: $now,
                timezone: $business->timezone,
            );

            if ($event !== null) {
                $created++;
            } else {
                $skipped++;
            }
        }

        return [
            'processed' => $processed,
            'created' => $created,
            'suppressed' => $suppressed,
            'skipped' => $skipped,
        ];
    }

    /**
     * Idempotently create an immutable reminder event.
     */
    public function createReminderEvent(
        string $businessId,
        string $statementId,
        string $statementNumber,
        string $eventType,
        string $currency,
        int $amountDueMinor,
        ?CarbonInterface $dueAt,
        string $coverageState,
        int $pendingPaymentMinor = 0,
        ?CarbonInterface $now = null,
        ?string $timezone = null,
    ): ?CommercialBillingReminderEvent {
        if ($timezone === null) {
            $timezone = Business::withoutGlobalScopes()->where('id', $businessId)->value('timezone');
        }

        $content = $this->generateContent(
            eventType: $eventType,
            statementNumber: $statementNumber,
            amountDueMinor: $amountDueMinor,
            currency: $currency,
            dueAt: $dueAt,
            coverageState: $coverageState,
            pendingPaymentMinor: $pendingPaymentMinor,
            timezone: $timezone,
        );

        $now = $now ? Carbon::instance($now) : Carbon::now();
        $id = (string) Str::uuid();

        CommercialBillingReminderEvent::query()->insertOrIgnore([
            'id' => $id,
            'business_id' => $businessId,
            'business_billing_statement_id' => $statementId,
            'event_type' => $eventType,
            'title' => $content['title'],
            'message' => $content['message'],
            'currency' => strtoupper($currency),
            'amount_due_minor' => $amountDueMinor,
            'due_at' => $dueAt,
            'pending_payment_minor' => $pendingPaymentMinor,
            'payment_coverage_state' => $coverageState,
            'created_at' => $now,
        ]);

        $eventRecord = CommercialBillingReminderEvent::query()
            ->where('business_billing_statement_id', $statementId)
            ->where('event_type', $eventType)
            ->first();

        if ($eventRecord !== null) {
            $statement = BusinessBillingStatement::withoutGlobalScopes()->find($statementId);
            if ($statement) {
                if ($eventType === CommercialBillingReminderEvent::EVENT_BILL_READY) {
                    event(new \App\Domain\Billing\Events\PpoStatementBillReadyEvent($statement, $now, null, $eventRecord->id));
                } elseif (in_array($eventType, [CommercialBillingReminderEvent::EVENT_PRE_DUE, CommercialBillingReminderEvent::EVENT_DUE], true)) {
                    event(new \App\Domain\Billing\Events\PpoStatementDueEvent($statement, $eventType, $now, null, $eventRecord->id));
                } elseif (in_array($eventType, [CommercialBillingReminderEvent::EVENT_OVERDUE_3, CommercialBillingReminderEvent::EVENT_OVERDUE_7], true)) {
                    event(new \App\Domain\Billing\Events\PpoStatementOverdueEvent($statement, $eventType, $now, null, $eventRecord->id));
                }
            }
        }

        return $eventRecord;
    }

    /**
     * Derive the authoritative dashboard reminder/payment state for a business.
     *
     * @return array<string, mixed>
     */
    public function getDashboardReminderState(Business $business): array
    {
        $finalizedStatements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('outstanding_minor', '>', 0)
            ->get();

        $pendingPayments = CommercialPayment::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', CommercialPayment::STATUS_PENDING)
            ->get();

        $allCurrencies = array_values(array_unique(array_filter(array_merge(
            $finalizedStatements->pluck('currency')->all(),
            $pendingPayments->pluck('currency')->all(),
            [$business->currency ?: 'PKR']
        ))));

        $currencySummaries = [];
        foreach ($allCurrencies as $currency) {
            $currency = strtoupper($currency);
            $cOut = (int) $finalizedStatements->where('currency', $currency)->sum('outstanding_minor');
            $cPend = (int) $pendingPayments->where('currency', $currency)->sum('amount_minor');

            if ($cOut <= 0) {
                $curState = 'clear';
            } elseif ($cPend >= $cOut) {
                $curState = 'payment_awaiting_verification';
            } elseif ($cPend > 0) {
                $curState = 'payment_partially_submitted';
            } else {
                $curState = 'action_required';
            }

            $currencySummaries[] = [
                'currency' => $currency,
                'state' => $curState,
                'outstanding' => [
                    'amount_minor' => $cOut,
                    'currency' => $currency,
                ],
                'pending_verification' => [
                    'amount_minor' => $cPend,
                    'currency' => $currency,
                ],
            ];
        }

        // Derive overall state and root amounts
        if (count($currencySummaries) === 1) {
            $primary = $currencySummaries[0];
            $overallState = $primary['state'];
            $rootOutstanding = $primary['outstanding'];
            $rootPending = $primary['pending_verification'];
        } else {
            // Multiple currencies: do NOT combine them mathematically
            $hasAction = in_array('action_required', array_column($currencySummaries, 'state'), true);
            $hasPartial = in_array('payment_partially_submitted', array_column($currencySummaries, 'state'), true);
            $hasAwaiting = in_array('payment_awaiting_verification', array_column($currencySummaries, 'state'), true);

            if ($hasAction) {
                $overallState = 'action_required';
            } elseif ($hasPartial) {
                $overallState = 'payment_partially_submitted';
            } elseif ($hasAwaiting) {
                $overallState = 'payment_awaiting_verification';
            } else {
                $overallState = 'clear';
            }

            $rootOutstanding = [
                'amount_minor' => null,
                'currency' => 'MULTI',
            ];
            $rootPending = [
                'amount_minor' => null,
                'currency' => 'MULTI',
            ];
        }

        // Fetch recent immutable events
        $events = CommercialBillingReminderEvent::query()
            ->with('statement')
            ->where('business_id', $business->id)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get();

        $formattedEvents = $events->map(fn (CommercialBillingReminderEvent $event): array => $this->formatEvent($event))->values()->all();

        return [
            'state' => $overallState,
            'outstanding' => $rootOutstanding,
            'pending_verification' => $rootPending,
            'latest_event' => $events->first() ? $this->formatEvent($events->first()) : null,
            'events' => $formattedEvents,
            'currencies' => $currencySummaries,
        ];
    }

    /**
     * Format a reminder event for client consumption.
     *
     * @return array<string, mixed>
     */
    public function formatEvent(CommercialBillingReminderEvent $event): array
    {
        return [
            'id' => (string) $event->id,
            'statement_id' => (string) $event->business_billing_statement_id,
            'statement_number' => $event->statement?->statement_number ?? null,
            'event_type' => $event->event_type,
            'title' => $event->title,
            'message' => $event->message,
            'currency' => $event->currency,
            'amount_due' => [
                'amount_minor' => (int) $event->amount_due_minor,
                'currency' => $event->currency,
            ],
            'amount_due_minor' => (int) $event->amount_due_minor,
            'due_at' => $event->due_at?->toIso8601String(),
            'payment_coverage_state' => $event->payment_coverage_state,
            'pending_payment' => [
                'amount_minor' => (int) $event->pending_payment_minor,
                'currency' => $event->currency,
            ],
            'pending_payment_minor' => (int) $event->pending_payment_minor,
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }

    /**
     * Generate simple restaurant-facing content for reminder events.
     *
     * @return array{title: string, message: string}
     */
    private function generateContent(
        string $eventType,
        string $statementNumber,
        int $amountDueMinor,
        string $currency,
        ?CarbonInterface $dueAt,
        string $coverageState,
        int $pendingPaymentMinor,
        ?string $timezone = null,
    ): array {
        $currency = strtoupper($currency);
        $amountFormatted = CommercialMoney::decimal($amountDueMinor);
        $pendingFormatted = CommercialMoney::decimal($pendingPaymentMinor);

        if ($dueAt !== null) {
            try {
                $tz = new DateTimeZone($timezone ?: 'UTC');
            } catch (\Throwable) {
                $tz = new DateTimeZone('UTC');
            }
            $dueDate = Carbon::instance($dueAt)->copy()->setTimezone($tz)->format('Y-m-d');
        } else {
            $dueDate = 'due date';
        }

        $titles = [
            CommercialBillingReminderEvent::EVENT_BILL_READY => 'Your weekly OrderPilot bill is ready.',
            CommercialBillingReminderEvent::EVENT_PRE_DUE => 'Your weekly bill is due in 2 days.',
            CommercialBillingReminderEvent::EVENT_DUE => 'Your weekly OrderPilot bill is due today.',
            CommercialBillingReminderEvent::EVENT_OVERDUE_3 => 'Your weekly OrderPilot bill is overdue.',
            CommercialBillingReminderEvent::EVENT_OVERDUE_7 => 'Your payment is still overdue and needs attention.',
        ];

        $title = $titles[$eventType] ?? 'Your weekly OrderPilot bill reminder.';

        if ($coverageState === CommercialBillingReminderEvent::COVERAGE_PARTIAL) {
            $partialNotice = "A payment of {$currency} {$pendingFormatted} has been submitted for verification, but the outstanding balance of {$currency} {$amountFormatted} remains due until verified. Further action may still be required.";

            $message = match ($eventType) {
                CommercialBillingReminderEvent::EVENT_BILL_READY => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is ready, due on {$dueDate}. {$partialNotice}",
                CommercialBillingReminderEvent::EVENT_PRE_DUE => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is due in 2 days on {$dueDate}. {$partialNotice}",
                CommercialBillingReminderEvent::EVENT_DUE => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is due today ({$dueDate}). {$partialNotice}",
                CommercialBillingReminderEvent::EVENT_OVERDUE_3 => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} was due on {$dueDate} and is now overdue. {$partialNotice}",
                CommercialBillingReminderEvent::EVENT_OVERDUE_7 => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is overdue and requires urgent attention. {$partialNotice}",
                default => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is pending. {$partialNotice}",
            };
        } else {
            $message = match ($eventType) {
                CommercialBillingReminderEvent::EVENT_BILL_READY => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is ready and due on {$dueDate}.",
                CommercialBillingReminderEvent::EVENT_PRE_DUE => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is due in 2 days on {$dueDate}.",
                CommercialBillingReminderEvent::EVENT_DUE => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is due today ({$dueDate}).",
                CommercialBillingReminderEvent::EVENT_OVERDUE_3 => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} was due on {$dueDate} and is now overdue.",
                CommercialBillingReminderEvent::EVENT_OVERDUE_7 => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} was due on {$dueDate} and is now overdue. Your payment requires urgent attention.",
                default => "Your weekly OrderPilot bill {$statementNumber} for {$currency} {$amountFormatted} is pending.",
            };
        }

        return [
            'title' => $title,
            'message' => $message,
        ];
    }
}
