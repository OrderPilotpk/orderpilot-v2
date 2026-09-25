<?php

namespace App\Domain\AI\Statements;

use App\Domain\AI\Accounting\BillingCycleResolver;
use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class BusinessAiBillingStatementService
{
    public function __construct(
        private readonly BillingCycleResolver $cycles,
        private readonly BillingStatementNumberGenerator $numbers,
    ) {}

    public function generateDraft(string $businessId, ?CarbonInterface $periodStart = null, ?CarbonInterface $periodEnd = null): BusinessAiBillingStatement
    {
        return DB::transaction(function () use ($businessId, $periodStart, $periodEnd) {
            $business = Business::query()->findOrFail($businessId);
            [$setting, $start, $end, $type, $billingType] = $this->resolvePeriod($business, $periodStart, $periodEnd);
            $aggregate = $this->aggregate($businessId, $start, $end);
            $key = $this->activeKey($businessId, $type, $start, $end);
            $statement = BusinessAiBillingStatement::query()->where('active_period_key', $key)->lockForUpdate()->first();
            if ($statement?->statement_status === BusinessAiBillingStatement::STATUS_FINALIZED) {
                return $statement;
            }
            if (! $statement) {
                $statement = BusinessAiBillingStatement::query()->create([
                    'business_id' => $businessId,
                    'statement_number' => $this->numbers->next($start->format('Ym')),
                    'billing_type' => $billingType, 'statement_type' => $type,
                    'currency' => $setting->currency ?: 'PKR',
                    'period_start' => $start, 'period_end' => $end,
                    'statement_status' => BusinessAiBillingStatement::STATUS_DRAFT,
                    'collection_status' => $type === BusinessAiBillingStatement::TYPE_PREPAID_SUMMARY
                        ? BusinessAiBillingStatement::COLLECTION_NOT_APPLICABLE
                        : BusinessAiBillingStatement::COLLECTION_UNPAID,
                    'provider_cost_pkr' => '0.000000000000',
                    'managed_service_fee_pkr' => '0.000000000000',
                    'billable_ai_total_pkr' => '0.000000000000',
                    'settled_amount_minor' => 0, 'final_payable_amount_minor' => 0, 'outstanding_amount_minor' => 0,
                    'usage_summary' => [], 'financial_snapshot' => [],
                    'active_period_key' => $key,
                    'created_by_type' => 'system',
                ]);
            }
            $this->applyAggregate($statement, $aggregate, $type);

            return $statement->refresh();
        });
    }

    public function finalize(BusinessAiBillingStatement|string $statement): BusinessAiBillingStatement
    {
        $statementId = $statement instanceof BusinessAiBillingStatement ? $statement->id : $statement;

        return DB::transaction(function () use ($statementId) {
            $statement = BusinessAiBillingStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();
            if ($statement->statement_status === BusinessAiBillingStatement::STATUS_FINALIZED) {
                return $statement;
            }
            if ($statement->statement_status === BusinessAiBillingStatement::STATUS_VOID) {
                throw new BillingStatementException('A void statement cannot be finalized.');
            }
            if (Carbon::parse($statement->period_end)->gt(now())) {
                throw new BillingStatementException('Only closed billing periods may be finalized.');
            }
            $aggregate = $this->aggregate($statement->business_id, Carbon::parse($statement->period_start), Carbon::parse($statement->period_end));
            $this->applyAggregate($statement, $aggregate, $statement->statement_type);
            $statement = $statement->refresh();
            $this->assertNoBlockingCalls($statement);
            $this->assertNoActiveReservations($statement);
            $amountMinor = $statement->statement_type === BusinessAiBillingStatement::TYPE_PREPAID_SUMMARY
                ? 0 : DecimalMath::toMinorUnitsHalfUp((string) $statement->billable_ai_total_pkr);
            $collectionStatus = $statement->statement_type === BusinessAiBillingStatement::TYPE_PREPAID_SUMMARY
                ? BusinessAiBillingStatement::COLLECTION_NOT_APPLICABLE
                : ($amountMinor === 0 ? BusinessAiBillingStatement::COLLECTION_PAID : BusinessAiBillingStatement::COLLECTION_UNPAID);
            $statement->forceFill([
                'statement_status' => BusinessAiBillingStatement::STATUS_FINALIZED,
                'collection_status' => $collectionStatus,
                'settled_amount_minor' => 0,
                'final_payable_amount_minor' => $amountMinor,
                'outstanding_amount_minor' => $amountMinor,
                'finalized_at' => now(),
            ])->save();

            return $statement->refresh();
        });
    }

    /** @return Builder<BusinessAiBillingStatement> */
    public function history(string $businessId): Builder
    {
        return BusinessAiBillingStatement::query()->where('business_id', $businessId)->latest('period_start');
    }

    /** @return array{late_financialized_calls: int, current_eligible_calls: int, statement_calls: int, unresolved_calls: int} */
    public function reconciliation(BusinessAiBillingStatement|string $statement): array
    {
        $statement = $statement instanceof BusinessAiBillingStatement
            ? $statement : BusinessAiBillingStatement::query()->whereKey($statement)->firstOrFail();
        $aggregate = $this->aggregate($statement->business_id, Carbon::parse($statement->period_start), Carbon::parse($statement->period_end));
        $statementCalls = (int) ($statement->usage_summary['provider_calls'] ?? 0);
        $currentCalls = (int) ($aggregate['usage_summary']['provider_calls'] ?? 0);

        return [
            'late_financialized_calls' => max(0, $currentCalls - $statementCalls),
            'current_eligible_calls' => $currentCalls,
            'statement_calls' => $statementCalls,
            'unresolved_calls' => (int) ($aggregate['diagnostics']['unresolved_calls_at_finalization'] ?? 0),
        ];
    }

    /** @return array{0: BusinessAiBillingSetting, 1: Carbon, 2: Carbon, 3: string, 4: string} */
    private function resolvePeriod(Business $business, ?CarbonInterface $periodStart, ?CarbonInterface $periodEnd): array
    {
        $setting = BusinessAiBillingSetting::query()->where('business_id', $business->id)->lockForUpdate()->first();
        if (! $setting) {
            throw new BillingStatementException('AI billing configuration is missing.');
        }
        if ($setting->billing_type === BusinessAiBillingSetting::BILLING_TYPE_POSTPAID) {
            if ($periodStart === null && $periodEnd === null) {
                $cycle = $this->cycles->current($setting->billing_cycle_anchor);
                $start = $cycle['start'];
                $end = $cycle['end'];
            } else {
                if ($periodStart === null || $periodEnd === null) {
                    throw new BillingStatementException('Both postpaid period boundaries are required.');
                }
                $start = Carbon::instance($periodStart)->startOfDay();
                $end = Carbon::instance($periodEnd)->startOfDay();
                $expected = $this->cycles->current($setting->billing_cycle_anchor, $start);
                if (! $expected['start']->equalTo($start) || ! $expected['end']->equalTo($end)) {
                    throw new BillingStatementException('Postpaid statement period must match the billing cycle.');
                }
            }
            $type = BusinessAiBillingStatement::TYPE_POSTPAID_STATEMENT;
        } else {
            if ($periodStart === null && $periodEnd === null) {
                $start = Carbon::now()->startOfMonth();
                $end = $start->copy()->addMonthNoOverflow();
            } elseif ($periodStart !== null && $periodEnd !== null) {
                $start = Carbon::instance($periodStart)->startOfDay();
                $end = Carbon::instance($periodEnd)->startOfDay();
            } else {
                throw new BillingStatementException('Both prepaid summary period boundaries are required.');
            }
            $type = BusinessAiBillingStatement::TYPE_PREPAID_SUMMARY;
        }
        if (! $start->lt($end)) {
            throw new BillingStatementException('Billing statement period must be non-empty.');
        }

        return [$setting, $start, $end, $type, $setting->billing_type];
    }

    /** @return array<string, mixed> */
    private function aggregate(string $businessId, Carbon $start, Carbon $end): array
    {
        $calls = AiProviderCall::query()->where('business_id', $businessId)->where('provider_mode', 'managed')
            ->where(function ($query) {
                $query->whereNull('metering_state')->orWhere('metering_state', AiProviderCall::METERING_STATE_FINALIZED);
            })
            ->where('financial_status', 'calculated')->whereNotNull('billable_ai_total_pkr')
            ->where(function ($query) use ($start, $end) {
                $query->where(function ($inner) use ($start, $end) {
                    $inner->whereNotNull('started_at')->where('started_at', '>=', $start)->where('started_at', '<', $end);
                })->orWhere(function ($inner) use ($start, $end) {
                    $inner->whereNull('started_at')->where('created_at', '>=', $start)->where('created_at', '<', $end);
                });
            })->get();
        $provider = $fee = $total = '0.000000000000';
        $tokens = ['input' => 0, 'output' => 0, 'thinking' => 0, 'cached_input' => 0, 'audio_input' => 0];
        $models = [];
        $successful = $failedBillable = 0;
        foreach ($calls as $call) {
            $provider = DecimalMath::add($provider, (string) ($call->provider_cost_pkr ?: '0'));
            $fee = DecimalMath::add($fee, (string) ($call->managed_service_fee_pkr ?: '0'));
            $total = DecimalMath::add($total, (string) ($call->billable_ai_total_pkr ?: '0'));
            $successful += $call->status === AiProviderCall::STATUS_SUCCESS ? 1 : 0;
            $failedBillable += $call->status === AiProviderCall::STATUS_FAILED ? 1 : 0;
            foreach (['input_tokens' => 'input', 'output_tokens' => 'output', 'thinking_tokens' => 'thinking', 'cached_input_tokens' => 'cached_input', 'audio_input_tokens' => 'audio_input'] as $field => $key) {
                $tokens[$key] += (int) ($call->{$field} ?: 0);
            }
            $model = (string) ($call->actual_model ?: $call->requested_model ?: 'unknown');
            $models[$model] = ['calls' => ($models[$model]['calls'] ?? 0) + 1];
        }
        $allCalls = AiProviderCall::query()->where('business_id', $businessId)->where('provider_mode', 'managed')
            ->where(function ($query) use ($start, $end) {
                $query->where(function ($inner) use ($start, $end) {
                    $inner->whereNotNull('started_at')->where('started_at', '>=', $start)->where('started_at', '<', $end);
                })->orWhere(function ($inner) use ($start, $end) {
                    $inner->whereNull('started_at')->where('created_at', '>=', $start)->where('created_at', '<', $end);
                });
            });
        $unresolved = (clone $allCalls)->where(function ($query) {
            $query->whereIn('metering_state', [AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE])
                ->orWhereIn('financial_status', ['pending', 'unresolved_fx', 'unresolved_fee'])
                ->orWhere(function ($inner) {
                    $inner->where('status', '!=', AiProviderCall::STATUS_FAILED)
                        ->where(function ($status) {
                            $status->whereNull('financial_status')->orWhere('financial_status', '!=', 'calculated');
                        });
                });
        })->count();
        $failedNoUsage = (clone $allCalls)->where('status', AiProviderCall::STATUS_FAILED)->where('financial_status', 'no_provider_cost')->count();

        $activeReservations = AiSpendReservation::query()->where('business_id', $businessId)->where('status', AiSpendReservation::STATUS_ACTIVE)
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->whereHas('providerCalls', function ($query) use ($start, $end) {
                $query->where(function ($inner) use ($start, $end) {
                    $inner->whereNotNull('started_at')->where('started_at', '>=', $start)->where('started_at', '<', $end)->orWhere(function ($fallback) use ($start, $end) {
                        $fallback->whereNull('started_at')->where('created_at', '>=', $start)->where('created_at', '<', $end);
                    });
                });
            })->count();

        return [
            'provider_cost_pkr' => $provider, 'managed_service_fee_pkr' => $fee, 'billable_ai_total_pkr' => $total,
            'usage_summary' => ['provider_calls' => $calls->count(), 'successful_calls' => $successful, 'failed_billable_calls' => $failedBillable, 'failed_no_usage_calls' => $failedNoUsage, 'tokens' => $tokens, 'models' => $models],
            'diagnostics' => ['unresolved_calls_at_finalization' => $unresolved, 'active_reservations_at_generation' => $activeReservations],
        ];
    }

    private function applyAggregate(BusinessAiBillingStatement $statement, array $aggregate, string $type): void
    {
        $statement->forceFill([
            'provider_cost_pkr' => $aggregate['provider_cost_pkr'],
            'managed_service_fee_pkr' => $aggregate['managed_service_fee_pkr'],
            'billable_ai_total_pkr' => $aggregate['billable_ai_total_pkr'],
            'usage_summary' => $aggregate['usage_summary'],
            'diagnostics' => $aggregate['diagnostics'],
            'financial_snapshot' => ['calculation_basis' => 'ai_provider_calls', 'period_semantics' => '[start,end)', 'provider_cost_pkr' => $aggregate['provider_cost_pkr'], 'managed_service_fee_pkr' => $aggregate['managed_service_fee_pkr'], 'billable_ai_total_pkr' => $aggregate['billable_ai_total_pkr'], 'final_rounding' => ['currency' => 'PKR', 'minor_unit_scale' => 2]],
            'collection_status' => $type === BusinessAiBillingStatement::TYPE_PREPAID_SUMMARY ? BusinessAiBillingStatement::COLLECTION_NOT_APPLICABLE : BusinessAiBillingStatement::COLLECTION_UNPAID,
        ])->save();
    }

    private function assertNoBlockingCalls(BusinessAiBillingStatement $statement): void
    {
        $count = (int) ($statement->diagnostics['unresolved_calls_at_finalization'] ?? 0);
        if ($count > 0) {
            throw new BillingStatementException("Cannot finalize with {$count} unresolved potentially billable provider call(s).");
        }
    }

    private function assertNoActiveReservations(BusinessAiBillingStatement $statement): void
    {
        $count = AiSpendReservation::query()->where('business_id', $statement->business_id)->where('status', AiSpendReservation::STATUS_ACTIVE)
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->whereHas('providerCalls', function ($query) use ($statement) {
                $query->where(function ($inner) use ($statement) {
                    $inner->whereNotNull('started_at')->where('started_at', '>=', $statement->period_start)->where('started_at', '<', $statement->period_end)->orWhere(function ($fallback) use ($statement) {
                        $fallback->whereNull('started_at')->where('created_at', '>=', $statement->period_start)->where('created_at', '<', $statement->period_end);
                    });
                });
            })->count();
        if ($count > 0) {
            throw new BillingStatementException("Cannot finalize with {$count} active reservation(s) linked to period activity.");
        }
    }

    private function activeKey(string $businessId, string $type, Carbon $start, Carbon $end): string
    {
        return implode(':', [$businessId, $type, $start->toISOString(), $end->toISOString()]);
    }
}
