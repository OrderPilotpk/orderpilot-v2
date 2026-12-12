<?php

namespace App\Domain\CommercialBilling;

use App\Jobs\GenerateCommercialStatementPdf;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\CommercialBillingCollection;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\OrderBillingEntry;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CommercialStatementService
{
    public function __construct(
        private readonly CommercialAuditService $audit,
        // No "= null" defaults: since Laravel 12 the container honours a constructor default and would NOT inject these, which silently ignored the
        // platform policy (payment terms, PDF and reminder switches) and fell back to config.
        private readonly ?CommercialPlatformPolicyService $policy,
        private readonly ?CommercialReceivingAccountService $receivingAccounts,
        private readonly ?CommercialStatementPdfService $pdfService,
        private readonly ?CommercialBillingReminderService $reminderService,
    ) {}

    public function generateDraft(string $businessId, CarbonInterface $periodStart, CarbonInterface $periodEnd, ?string $actorId = null): BusinessBillingStatement
    {
        if ($periodEnd->lessThanOrEqualTo($periodStart)) {
            throw new InvalidArgumentException('COMMERCIAL_STATEMENT_PERIOD_INVALID: period_end must be after period_start.');
        }

        return DB::transaction(function () use ($businessId, $periodStart, $periodEnd, $actorId): BusinessBillingStatement {
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $statement = BusinessBillingStatement::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('period_start', $periodStart)
                ->where('period_end', $periodEnd)
                ->lockForUpdate()
                ->first();

            if ($statement?->statement_status === BusinessBillingStatement::STATUS_FINALIZED) {
                return $statement;
            }

            // A restaurant that pays from its prepaid wallet never gets a weekly statement (an old finalized one stays readable).
            app(BillingModeService::class)->assertLegacyBilling($businessId, 'COMMERCIAL_PAYG_NO_STATEMENTS', 'This restaurant pays from its prepaid wallet, so weekly statements are not generated.');

            if (! $statement) {
                try {
                    $statement = BusinessBillingStatement::withoutGlobalScopes()->create([
                        'business_id' => $businessId,
                        'statement_number' => $this->nextStatementNumber($businessId, $periodStart),
                        'period_start' => $periodStart,
                        'period_end' => $periodEnd,
                        'currency' => strtoupper((string) (Business::query()->whereKey($businessId)->value('currency') ?: 'PKR')),
                        'statement_status' => BusinessBillingStatement::STATUS_OPEN,
                        'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID,
                    ]);
                    $this->audit->record($businessId, 'statement_created', $statement, 'user', $actorId);
                } catch (QueryException $exception) {
                    if (! $this->isUniqueViolation($exception)) {
                        throw $exception;
                    }
                    $statement = BusinessBillingStatement::withoutGlobalScopes()
                        ->where('business_id', $businessId)
                        ->where('period_start', $periodStart)
                        ->where('period_end', $periodEnd)
                        ->lockForUpdate()
                        ->firstOrFail();
                }
            }

            return $this->refreshOpen($statement);
        });
    }

    public function finalize(BusinessBillingStatement|string $statement, ?string $actorId = null, ?string $reason = null, string $actorType = 'user'): BusinessBillingStatement
    {
        if (! in_array($actorType, ['system', 'user'], true)) {
            throw new InvalidArgumentException('COMMERCIAL_STATEMENT_ACTOR_TYPE_INVALID: actor_type must be system or user.');
        }

        if ($actorType === 'system') {
            $actorId = null;
        }

        $statementId = $statement instanceof BusinessBillingStatement ? $statement->id : $statement;
        $businessId = (string) BusinessBillingStatement::withoutGlobalScopes()->findOrFail($statementId)->business_id;

        try {
            return DB::transaction(function () use ($statementId, $businessId, $actorId, $reason, $actorType): BusinessBillingStatement {
                Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
                $current = BusinessBillingStatement::withoutGlobalScopes()->lockForUpdate()->findOrFail($statementId);
                if ($current->statement_status === BusinessBillingStatement::STATUS_FINALIZED) {
                    return $current;
                }
                if ($current->statement_status !== BusinessBillingStatement::STATUS_OPEN) {
                    throw new CommercialAccountingException('COMMERCIAL_STATEMENT_NOT_OPEN: Only open statements can be finalized.');
                }
                app(BillingModeService::class)->assertLegacyBilling($businessId, 'COMMERCIAL_PAYG_NO_STATEMENTS', 'This restaurant pays from its prepaid wallet, so weekly statements are not finalized.');

                $entries = $this->entriesForPeriod($current, false, true);
                $claimed = BusinessBillingStatementItem::withoutGlobalScopes()
                    ->whereIn('order_billing_entry_id', $entries->pluck('id'))
                    ->where('business_billing_statement_id', '!=', $current->id)
                    ->first();
                if ($claimed) {
                    throw new CommercialAccountingException('COMMERCIAL_STATEMENT_ENTRY_ALREADY_CLAIMED: An order in this period already belongs to another finalized statement.');
                }

                $current = $this->applyEntries($current, $entries);
                $old = $current->only(['gross_fee_minor', 'adjustments_minor', 'final_payable_minor', 'entry_snapshot']);
                $timestamp = now();
                if ($entries->isNotEmpty()) {
                    BusinessBillingStatementItem::withoutGlobalScopes()->insert($entries->map(fn (OrderBillingEntry $entry): array => [
                        'id' => (string) Str::uuid(),
                        'business_billing_statement_id' => $current->id,
                        'order_billing_entry_id' => $entry->id,
                        'business_id' => $current->business_id,
                        'restaurant_order_id' => $entry->restaurant_order_id,
                        'order_number_snapshot' => $entry->order_number_snapshot,
                        'eligible_value_minor' => (int) $entry->eligible_value_minor,
                        'fee_amount_minor' => (int) $entry->fee_amount_minor,
                        'currency' => $entry->currency,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ])->all());
                }
                $receivingSnapshot = $this->receivingAccounts?->getActiveSnapshot()
                    ?? app(CommercialReceivingAccountService::class)->getActiveSnapshot();
                $current->update([
                    'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
                    'finalized_at' => $timestamp,
                    'due_at' => $current->period_end->copy()->addDays($this->paymentTermsDays()),
                    'finalized_by_type' => $actorType,
                    'finalized_by_id' => $actorId,
                    'receiving_accounts_snapshot' => $receivingSnapshot,
                ]);

                $documentIdToDispatch = null;
                $isPdfEnabled = $this->policy?->isPdfGenerationEnabled()
                    ?? app(CommercialPlatformPolicyService::class)->isPdfGenerationEnabled();

                if ($isPdfEnabled) {
                    $pdfService = $this->pdfService ?? app(CommercialStatementPdfService::class);
                    $business = Business::query()->whereKey($businessId)->firstOrFail();
                    $document = $pdfService->createQueuedDocument(
                        statement: $current,
                        business: $business,
                        entries: $entries,
                    );
                    if ($document !== null) {
                        $documentIdToDispatch = $document->id;
                    }
                }

                $isRemindersEnabled = $this->policy?->isRemindersEnabled()
                    ?? app(CommercialPlatformPolicyService::class)->isRemindersEnabled();

                if ($isRemindersEnabled) {
                    $reminderService = $this->reminderService ?? app(CommercialBillingReminderService::class);
                    $reminderService->createBillReadyEvent($current);
                }

                $this->audit->record($current->business_id, 'statement_finalized', $current, $actorType, $actorId, $reason, null, $old, $current->only(['gross_fee_minor', 'adjustments_minor', 'final_payable_minor', 'entry_snapshot', 'due_at']));

                if ($documentIdToDispatch !== null) {
                    DB::afterCommit(function () use ($documentIdToDispatch): void {
                        try {
                            dispatch(new GenerateCommercialStatementPdf($documentIdToDispatch));
                        } catch (\Throwable $e) {
                            Log::error('COMMERCIAL_STATEMENT_PDF_DISPATCH_FAILED: Failed to dispatch PDF generation after commit.', [
                                'document_id' => $documentIdToDispatch,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    });
                }

                return $current->fresh();
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception) && str_contains(strtolower($exception->getMessage()), 'business_billing_statement_items')) {
                throw new CommercialAccountingException('COMMERCIAL_STATEMENT_ENTRY_ALREADY_CLAIMED: An order in this period already belongs to another finalized statement.', previous: $exception);
            }

            throw $exception;
        }
    }

    public function refreshOpen(BusinessBillingStatement $statement): BusinessBillingStatement
    {
        if ($statement->statement_status !== BusinessBillingStatement::STATUS_OPEN) {
            return $statement;
        }

        return $this->applyEntries($statement, $this->entriesForPeriod($statement));
    }

    private function applyEntries(BusinessBillingStatement $statement, Collection $entries): BusinessBillingStatement
    {
        $entryIds = $entries->pluck('id')->values()->all();
        $adjustments = BillingAdjustment::withoutGlobalScopes()
            ->where('business_id', $statement->business_id)
            ->where(function ($query) use ($statement, $entryIds) {
                $query->where('business_billing_statement_id', $statement->id);
                if ($entryIds !== []) {
                    $query->orWhereIn('order_billing_entry_id', $entryIds);
                }
            })
            ->sum('amount_minor');
        $gross = (int) $entries->sum(fn (OrderBillingEntry $entry): int => (int) $entry->fee_amount_minor);
        $adjustmentMinor = (int) $adjustments;
        $final = $gross + $adjustmentMinor;
        if ($final < 0) {
            throw new CommercialAccountingException('COMMERCIAL_STATEMENT_NEGATIVE_PAYABLE: Adjustments cannot reduce payable below zero.');
        }

        $statement->update([
            'billable_orders' => $entries->count(),
            'eligible_order_value_minor' => (int) $entries->sum(fn (OrderBillingEntry $entry): int => (int) $entry->eligible_value_minor),
            'gross_fee_minor' => $gross,
            'adjustments_minor' => $adjustmentMinor,
            'final_payable_minor' => $final,
            'outstanding_minor' => max(0, $final - (int) $statement->settled_minor),
            'entry_snapshot' => $entryIds,
        ]);

        return $statement->fresh();
    }

    public function recalculateCollectionTotals(BusinessBillingStatement $statement): BusinessBillingStatement
    {
        $legacySettled = (int) CommercialBillingCollection::withoutGlobalScopes()
            ->where('business_billing_statement_id', $statement->id)
            ->sum('amount_minor');
        $verifiedPaymentSettled = (int) CommercialPaymentAllocation::withoutGlobalScopes()
            ->where('business_billing_statement_id', $statement->id)
            ->whereHas('payment', fn ($payment) => $payment->where('status', CommercialPayment::STATUS_VERIFIED))
            ->sum('amount_minor');
        $settled = $legacySettled + $verifiedPaymentSettled;
        $outstanding = max(0, (int) $statement->final_payable_minor - $settled);
        $status = $settled <= 0
            ? BusinessBillingStatement::COLLECTION_UNPAID
            : ($outstanding === 0 ? BusinessBillingStatement::COLLECTION_PAID : BusinessBillingStatement::COLLECTION_PARTIAL);
        $statement->update(['settled_minor' => $settled, 'outstanding_minor' => $outstanding, 'collection_status' => $status]);

        return $statement->fresh();
    }

    private function entriesForPeriod(BusinessBillingStatement $statement, bool $excludeClaimed = true, bool $lock = false): Collection
    {
        // Defence in depth: a prepaid restaurant's fees are charged to the wallet only, never to a statement.
        if (app(BillingModeService::class)->isPrepaid((string) $statement->business_id)) {
            return new Collection;
        }

        $query = OrderBillingEntry::withoutGlobalScopes()
            ->with('order')
            ->where('business_id', $statement->business_id)
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)
            ->whereHas('order', function ($query) use ($statement) {
                $query->where('business_id', $statement->business_id)
                    ->where('completed_at', '>=', $statement->period_start)
                    ->where('completed_at', '<', $statement->period_end);
            });
        // An order on the prepaid wallet path is charged to the wallet only, whatever became of it (settled, released,
        // refunded): it never appears on a weekly statement, so it can never be billed twice.
        $query->whereNotExists(function ($wallet) {
            $wallet->select(DB::raw(1))->from('wallet_reservations')
                ->whereColumn('wallet_reservations.business_id', 'order_billing_entries.business_id')
                ->where('wallet_reservations.source_type', 'restaurant_order')
                ->whereRaw('wallet_reservations.source_id = CAST(order_billing_entries.restaurant_order_id AS VARCHAR(64))');
        });
        if ($excludeClaimed) {
            $query->whereDoesntHave('statementItem');
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function nextStatementNumber(string $businessId, CarbonInterface $periodStart): string
    {
        $prefix = 'COM-'.$periodStart->format('Ym').'-'.$businessId.'-';
        $sequence = BusinessBillingStatement::withoutGlobalScopes()->where('statement_number', 'like', $prefix.'%')->count() + 1;

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }

    private function paymentTermsDays(): int
    {
        return $this->policy?->getPaymentTermsDays()
            ?? max(1, min(30, (int) config('commercial_billing.payment_terms_days', 7)));
    }
}
