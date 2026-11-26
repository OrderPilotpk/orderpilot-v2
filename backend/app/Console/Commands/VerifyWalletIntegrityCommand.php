<?php

namespace App\Console\Commands;

use App\Domain\Agent\BusinessIncidentService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\BusinessWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Re-derives every restaurant wallet from its ledger (WalletService::verifyIntegrity) and raises an alert for any
 * difference. Read-only: it never changes a wallet. Scheduled daily (routes/console.php).
 */
class VerifyWalletIntegrityCommand extends Command
{
    protected $signature = 'wallet:verify-integrity';

    protected $description = 'Verify every wallet balance and reservation total against its ledger and alert on a mismatch';

    public function handle(WalletService $wallets, BusinessIncidentService $incidents): int
    {
        $checked = 0;
        $mismatched = 0;

        BusinessWallet::withoutGlobalScopes()->select(['id', 'business_id'])->orderBy('id')->chunkById(200, function ($chunk) use ($wallets, $incidents, &$checked, &$mismatched) {
            foreach ($chunk as $wallet) {
                $checked++;
                $result = $wallets->verifyIntegrity((string) $wallet->business_id);
                if ($result['ok']) {
                    // A fixed wallet closes its earlier alert.
                    $incidents->resolve((string) $wallet->business_id, [BusinessIncidentService::KIND_WALLET_INTEGRITY]);

                    continue;
                }

                $mismatched++;
                $detail = implode(' ', $result['issues']);
                Log::critical('Wallet integrity mismatch', ['business_id' => $wallet->business_id, 'wallet_id' => $wallet->id, 'issues' => $result['issues']]);
                // One open incident per restaurant; it is e-mailed to the platform owner at most once per cooldown.
                $incidents->record((string) $wallet->business_id, BusinessIncidentService::KIND_WALLET_INTEGRITY, $detail);
            }
        });

        $this->info("Wallets checked: {$checked}; mismatches: {$mismatched}.");

        return $mismatched === 0 ? self::SUCCESS : self::FAILURE;
    }
}
