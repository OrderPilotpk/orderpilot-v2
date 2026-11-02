<?php

namespace App\Console\Commands;

use App\Domain\Billing\ExistingBusinessBillingClassifier;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPayment;
use App\Models\OrderBillingEntry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

final class AssertBillingContractRolloutReadyCommand extends Command
{
    private const READY = 'READY';
    private const SAFE_PPO_NEEDS_BACKFILL = 'SAFE_PPO_NEEDS_BACKFILL';
    private const AMBIGUOUS = 'AMBIGUOUS';
    private const UNCLASSIFIED_ACTIVE = 'UNCLASSIFIED_ACTIVE';
    private const CONTRACT_CONFLICT = 'CONTRACT_CONFLICT';
    private const OUT_OF_SCOPE = 'OUT_OF_SCOPE';

    protected $signature = 'billing:assert-contract-rollout-ready
                            {--at= : Rollout timestamp as an ISO-8601 value; defaults to now}';

    protected $description = 'Read-only gate that blocks traffic promotion until active businesses have safe explicit billing contracts.';

    protected $help = <<<'HELP'
Run after billing-contract schema migration and after reviewing the dry-run backfill report:
  php artisan billing:assert-contract-rollout-ready

For a deterministic review timestamp:
  php artisan billing:assert-contract-rollout-ready --at=2026-10-09T12:00:00Z

This command performs no writes. Any unsafe active business returns a nonzero exit code.
HELP;

    public function handle(ExistingBusinessBillingClassifier $classifier): int
    {
        try {
            $at = $this->rolloutTimestamp();
        } catch (Throwable) {
            $this->error('Invalid --at timestamp. Supply an ISO-8601 timestamp with an explicit timezone.');

            return self::FAILURE;
        }

        $results = [];
        Business::query()->orderBy('id')->chunkById(100, function ($businesses) use ($classifier, $at, &$results): void {
            foreach ($businesses as $business) {
                $results[] = $this->inspectBusiness($business, $classifier, $at);
            }
        }, 'id');

        $this->line('Billing contract rollout timestamp: '.$at->toIso8601String());
        $this->line('Business ID | Scope | Result | Action');
        foreach ($results as $result) {
            $this->line(sprintf(
                '%s | %s | %s | %s',
                $result['business_id'],
                $result['scope'],
                $result['status'],
                $result['action'],
            ));
        }

        $statuses = [self::READY, self::SAFE_PPO_NEEDS_BACKFILL, self::AMBIGUOUS, self::UNCLASSIFIED_ACTIVE, self::CONTRACT_CONFLICT, self::OUT_OF_SCOPE];
        $counts = collect($statuses)->mapWithKeys(fn (string $status): array => [
            strtolower($status) => collect($results)->where('status', $status)->count(),
        ]);
        $blocking = collect($results)->where('blocking', true)->count();
        $this->info(sprintf(
            'Billing contract rollout readiness: checked=%d, ready=%d, out_of_scope=%d.',
            count($results),
            $counts['ready'],
            $counts['out_of_scope'],
        ));
        $this->info(sprintf(
            'Unsafe: safe_ppo_needs_backfill=%d, ambiguous=%d, unclassified_active=%d, contract_conflict=%d, blocking=%d.',
            $counts['safe_ppo_needs_backfill'],
            $counts['ambiguous'],
            $counts['unclassified_active'],
            $counts['contract_conflict'],
            $blocking,
        ));

        return $blocking > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{business_id:string,scope:string,status:string,action:string,blocking:bool} */
    private function inspectBusiness(Business $business, ExistingBusinessBillingClassifier $classifier, CarbonImmutable $at): array
    {
        $activeApproved = (bool) $business->is_active && ($business->approval_status ?? 'approved') === 'approved';
        if (! $activeApproved) {
            return $this->result($business, 'inactive_or_pending', self::OUT_OF_SCOPE, 'NO_TRAFFIC_PROMOTION_IMPACT', false);
        }

        $contracts = BusinessBillingContract::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();

        if ($contracts->isEmpty()) {
            $classification = $classifier->classify($business);

            return match ($classification['classification']) {
                ExistingBusinessBillingClassifier::SAFE_PPO => $this->result($business, 'active', self::SAFE_PPO_NEEDS_BACKFILL, 'REVIEW_THEN_RUN_APPROVED_PPO_BACKFILL', true),
                ExistingBusinessBillingClassifier::AMBIGUOUS,
                ExistingBusinessBillingClassifier::SAFE_MONTHLY => $this->result($business, 'active', self::AMBIGUOUS, 'MANUAL_BILLING_MODEL_REVIEW_REQUIRED', true),
                default => $this->result($business, 'active', self::UNCLASSIFIED_ACTIVE, 'EXPLICIT_BILLING_CONTRACT_REQUIRED', true),
            };
        }

        $contractIssues = $this->contractIssues($contracts, $at);
        if ($contractIssues !== []) {
            return $this->result($business, 'active', self::CONTRACT_CONFLICT, implode(',', $contractIssues), true);
        }

        $historicalIssues = $this->historicalPpoCoverageIssues($business, $contracts);
        if ($historicalIssues !== []) {
            return $this->result($business, 'active', self::CONTRACT_CONFLICT, implode(',', $historicalIssues), true);
        }

        return $this->result($business, 'active', self::READY, 'NONE', false);
    }

    /** @param Collection<int,BusinessBillingContract> $contracts @return array<int,string> */
    private function contractIssues(Collection $contracts, CarbonImmutable $at): array
    {
        $issues = [];
        foreach ($contracts as $index => $contract) {
            if (! in_array($contract->billing_model, BusinessBillingContract::BILLING_MODELS, true)) {
                $issues[] = 'UNSUPPORTED_CONTRACT_MODEL';
            }
            if (! $contract->effective_from instanceof CarbonInterface
                || ($contract->effective_until !== null && (! $contract->effective_until instanceof CarbonInterface || $contract->effective_until->lessThanOrEqualTo($contract->effective_from)))) {
                $issues[] = 'INVALID_CONTRACT_PERIOD';
                continue;
            }
            foreach ($contracts->slice($index + 1) as $other) {
                if ($other->effective_from instanceof CarbonInterface && $this->periodsOverlap($contract, $other)) {
                    $issues[] = 'OVERLAPPING_CONTRACT_PERIODS';
                    break 2;
                }
            }
        }

        $current = $contracts->filter(fn (BusinessBillingContract $contract): bool =>
            $contract->effective_from instanceof CarbonInterface
            && $contract->effective_from->lessThanOrEqualTo($at)
            && ($contract->effective_until === null || ($contract->effective_until instanceof CarbonInterface && $contract->effective_until->greaterThan($at)))
        );
        if ($current->count() !== 1) {
            $issues[] = 'CURRENT_CONTRACT_MISSING_OR_CONTRADICTORY';
        }

        return array_values(array_unique($issues));
    }

    /** @param Collection<int,BusinessBillingContract> $contracts @return array<int,string> */
    private function historicalPpoCoverageIssues(Business $business, Collection $contracts): array
    {
        $issues = [];
        $ppoContracts = $contracts->where('billing_model', BusinessBillingContract::MODEL_PAY_PER_ORDER);

        $pricingDates = BusinessBillingPricingVersion::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->pluck('effective_from');
        foreach ($pricingDates as $date) {
            if (! $this->hasPpoAt($ppoContracts, CarbonImmutable::parse((string) $date))) {
                $issues[] = 'PPO_PRICING_OUTSIDE_CONTRACT';
                break;
            }
        }

        $entries = OrderBillingEntry::withoutGlobalScopes()
            ->leftJoin('restaurant_orders', 'restaurant_orders.id', '=', 'order_billing_entries.restaurant_order_id')
            ->where('order_billing_entries.business_id', $business->id)
            ->get([
                'order_billing_entries.created_at as entry_created_at',
                'restaurant_orders.completed_at as order_completed_at',
            ]);
        foreach ($entries as $entry) {
            $eventAt = $entry->order_completed_at ?? $entry->entry_created_at ?? $business->created_at;
            if ($eventAt === null || ! $this->hasPpoAt($ppoContracts, CarbonImmutable::parse((string) $eventAt))) {
                $issues[] = 'COMMERCIAL_ENTRY_OUTSIDE_PPO_CONTRACT';
                break;
            }
        }

        $statements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereIn('statement_status', [BusinessBillingStatement::STATUS_FINALIZED, BusinessBillingStatement::STATUS_DISPUTED])
            ->get(['period_start', 'period_end']);
        foreach ($statements as $statement) {
            if (! $this->hasPpoOverlap($ppoContracts, CarbonImmutable::instance($statement->period_start), CarbonImmutable::instance($statement->period_end))) {
                $issues[] = 'COMMERCIAL_STATEMENT_OUTSIDE_PPO_CONTRACT';
                break;
            }
        }

        if (CommercialPayment::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', CommercialPayment::STATUS_VERIFIED)
            ->exists() && $ppoContracts->isEmpty()) {
            $issues[] = 'VERIFIED_COMMERCIAL_PAYMENT_WITHOUT_PPO_CONTRACT';
        }

        return array_values(array_unique($issues));
    }

    /** @param Collection<int,BusinessBillingContract> $contracts */
    private function hasPpoAt(Collection $contracts, CarbonImmutable $at): bool
    {
        return $contracts->contains(fn (BusinessBillingContract $contract): bool =>
            $contract->effective_from instanceof CarbonInterface
            && $contract->effective_from->lessThanOrEqualTo($at)
            && ($contract->effective_until === null || ($contract->effective_until instanceof CarbonInterface && $contract->effective_until->greaterThan($at)))
        );
    }

    /** @param Collection<int,BusinessBillingContract> $contracts */
    private function hasPpoOverlap(Collection $contracts, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return $contracts->contains(fn (BusinessBillingContract $contract): bool =>
            $contract->effective_from instanceof CarbonInterface
            && $contract->effective_from->lessThan($end)
            && ($contract->effective_until === null || ($contract->effective_until instanceof CarbonInterface && $contract->effective_until->greaterThan($start)))
        );
    }

    private function periodsOverlap(BusinessBillingContract $first, BusinessBillingContract $second): bool
    {
        return ($second->effective_until === null || $first->effective_from->lessThan($second->effective_until))
            && ($first->effective_until === null || $second->effective_from->lessThan($first->effective_until));
    }

    private function rolloutTimestamp(): CarbonImmutable
    {
        $value = $this->option('at');
        if ($value === null || trim((string) $value) === '') {
            return CarbonImmutable::now()->startOfSecond();
        }
        $value = trim((string) $value);
        if (! preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $value)) {
            throw new \InvalidArgumentException('Explicit timezone required.');
        }

        return CarbonImmutable::parse($value)->startOfSecond();
    }

    /** @return array{business_id:string,scope:string,status:string,action:string,blocking:bool} */
    private function result(Business $business, string $scope, string $status, string $action, bool $blocking): array
    {
        return [
            'business_id' => (string) $business->id,
            'scope' => $scope,
            'status' => $status,
            'action' => $action,
            'blocking' => $blocking,
        ];
    }
}
