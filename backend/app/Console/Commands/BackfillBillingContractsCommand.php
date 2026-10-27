<?php

namespace App\Console\Commands;

use App\Domain\Billing\BillingContractService;
use App\Domain\Billing\ExistingBusinessBillingClassifier;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use Illuminate\Console\Command;
use LogicException;
use Throwable;

final class BackfillBillingContractsCommand extends Command
{
    private const BATCH_SIZE = 100;

    private const BACKFILL_REASON = 'Historical Pay Per Order billing contract backfill';

    protected $signature = 'billing:backfill-contracts
                            {--apply : Create contracts for currently SAFE_PPO businesses}
                            {--business= : Restrict processing to one business UUID}';

    protected $description = 'Classify existing businesses and, only with --apply, backfill safe Pay Per Order billing contracts.';

    public function handle(ExistingBusinessBillingClassifier $classifier, BillingContractService $contracts): int
    {
        $apply = (bool) $this->option('apply');
        $stats = [
            'scanned' => 0,
            'safe_ppo' => 0,
            'safe_monthly' => 0,
            'ambiguous' => 0,
            'unclassified' => 0,
            'existing_contract' => 0,
            'would_create' => 0,
            'created' => 0,
            'conflict' => 0,
            'failed' => 0,
        ];

        $query = Business::query()->orderBy('id');
        if ($businessId = $this->option('business')) {
            $query->whereKey((string) $businessId);
        }

        $query->chunkById(self::BATCH_SIZE, function ($businesses) use ($apply, $classifier, $contracts, &$stats): void {
            foreach ($businesses as $business) {
                $stats['scanned']++;

                try {
                    if (BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->exists()) {
                        $stats['existing_contract']++;

                        continue;
                    }

                    // Classify current persisted state immediately before every write decision.
                    $result = $classifier->classify($business);
                    $classification = $result['classification'];
                    if ($classification === ExistingBusinessBillingClassifier::SAFE_PPO) {
                        $stats['safe_ppo']++;
                        if (! $apply) {
                            $stats['would_create']++;

                            continue;
                        }

                        $contracts->create(
                            $business->id,
                            BusinessBillingContract::MODEL_PAY_PER_ORDER,
                            $result['effective_from'],
                            self::BACKFILL_REASON,
                            null,
                            null,
                        );
                        $stats['created']++;

                        continue;
                    }

                    if ($classification === ExistingBusinessBillingClassifier::SAFE_MONTHLY) {
                        $stats['safe_monthly']++;
                    } elseif ($classification === ExistingBusinessBillingClassifier::AMBIGUOUS) {
                        $stats['ambiguous']++;
                    } else {
                        $stats['unclassified']++;
                    }
                } catch (LogicException $exception) {
                    if (str_starts_with($exception->getMessage(), 'BILLING_CONTRACT_OVERLAP')) {
                        $stats['conflict']++;

                        continue;
                    }

                    $stats['failed']++;
                    $this->warn("Failed {$business->id}: BILLING_CONTRACT_BACKFILL_FAILED");
                } catch (Throwable) {
                    $stats['failed']++;
                    $this->warn("Failed {$business->id}: BILLING_CONTRACT_BACKFILL_FAILED");
                }
            }
        }, 'id');

        $mode = $apply ? 'apply' : 'dry-run';
        $this->info(sprintf(
            'Billing contract backfill (%s): scanned=%d, safe_ppo=%d, safe_monthly=%d, ambiguous=%d, unclassified=%d, existing_contract=%d, would_create=%d, created=%d, conflict=%d, failed=%d.',
            $mode,
            $stats['scanned'],
            $stats['safe_ppo'],
            $stats['safe_monthly'],
            $stats['ambiguous'],
            $stats['unclassified'],
            $stats['existing_contract'],
            $stats['would_create'],
            $stats['created'],
            $stats['conflict'],
            $stats['failed'],
        ));

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
