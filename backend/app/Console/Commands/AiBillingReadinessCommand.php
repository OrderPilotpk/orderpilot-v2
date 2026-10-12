<?php

namespace App\Console\Commands;

use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Illuminate\Console\Command;

class AiBillingReadinessCommand extends Command
{
    protected $signature = 'ai:billing-readiness {--mode=managed : Provider mode to check (managed, business_api, all)} {--limit=100}';

    protected $description = 'List AI-enabled businesses missing required billing configuration or BYOK credentials';

    public function handle(BusinessAiCredentialResolver $credentials): int
    {
        $modeOption = strtolower((string) $this->option('mode'));
        if (! in_array($modeOption, ['managed', 'business_api', 'all'], true)) {
            $this->error("Invalid mode: {$modeOption}. Supported modes: managed, business_api, all.");

            return self::FAILURE;
        }

        $allEnabled = Business::query()
            ->with(['aiSetting', 'aiBillingSetting', 'latestSubscription'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Business $business) => $business->isAiEnabled());

        if ($modeOption === 'managed' || $modeOption === 'all') {
            $managedBusinesses = $allEnabled
                ->filter(fn (Business $business) => ($business->aiSetting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED) === BusinessAiSetting::PROVIDER_MODE_MANAGED);

            $missingBilling = $managedBusinesses
                ->filter(fn (Business $business) => ! $business->aiBillingSetting?->isValidManagedConfiguration());

            $rows = $missingBilling
                ->take(max(1, (int) $this->option('limit')))
                ->map(fn (Business $business) => [
                    $business->id,
                    $business->name,
                    BusinessAiSetting::PROVIDER_MODE_MANAGED,
                    $business->isAiEnabled() ? 'yes' : 'no',
                    'missing_billing_config',
                ])->all();

            $this->table(['Business ID', 'Business', 'Provider mode', 'AI enabled', 'Issue'], $rows);
            $this->info(sprintf(
                'Managed Summary: AI-enabled managed=%d; billing configured=%d; billing required=%d.',
                $managedBusinesses->count(),
                $managedBusinesses->count() - $missingBilling->count(),
                $missingBilling->count(),
            ));
        }

        if ($modeOption === 'business_api' || $modeOption === 'all') {
            $byokBusinesses = $allEnabled
                ->filter(fn (Business $business) => $business->aiSetting?->provider_mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API);

            $missingCredential = $byokBusinesses
                ->filter(fn (Business $business) => ! $credentials->hasValidCredential($business));

            $rows = $missingCredential
                ->take(max(1, (int) $this->option('limit')))
                ->map(fn (Business $business) => [
                    $business->id,
                    $business->name,
                    BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
                    $business->isAiEnabled() ? 'yes' : 'no',
                    'missing_or_invalid_credential',
                ])->all();

            $this->table(['Business ID', 'Business', 'Provider mode', 'AI enabled', 'Issue'], $rows);
            $this->info(sprintf(
                'Business API Summary: AI-enabled BYOK=%d; credential operational=%d; credential required=%d.',
                $byokBusinesses->count(),
                $byokBusinesses->count() - $missingCredential->count(),
                $missingCredential->count(),
            ));
        }

        return self::SUCCESS;
    }
}
