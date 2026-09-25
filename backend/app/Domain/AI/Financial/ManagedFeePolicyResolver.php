<?php

namespace App\Domain\AI\Financial;

use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiSetting;
use App\Services\PlatformSettingsService;

class ManagedFeePolicyResolver
{
    public function __construct(private readonly PlatformSettingsService $platformSettings) {}

    /** @return array{mode: string, percent: string|null} */
    public function snapshot(string $businessId, ?string $providerMode): array
    {
        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return ['mode' => 'not_applicable', 'percent' => '0.000'];
        }

        if ($providerMode !== BusinessAiSetting::PROVIDER_MODE_MANAGED) {
            return ['mode' => 'unknown', 'percent' => null];
        }

        $setting = BusinessAiBillingSetting::query()->where('business_id', $businessId)->first();
        if ($setting?->managed_fee_mode === BusinessAiBillingSetting::FEE_MODE_CUSTOM
            && $this->validPercent($setting->managed_fee_percent)) {
            return ['mode' => BusinessAiBillingSetting::FEE_MODE_CUSTOM, 'percent' => $this->decimal((string) $setting->managed_fee_percent, 3)];
        }

        $global = $this->platformSettings->getManagedAiServiceFeePercent();

        return [
            'mode' => BusinessAiBillingSetting::FEE_MODE_GLOBAL,
            'percent' => $this->validPercent($global) ? $this->decimal((string) $global, 3) : null,
        ];
    }

    public function validPercent(mixed $percent): bool
    {
        if (! is_string($percent) && ! is_int($percent) && ! is_float($percent)) {
            return false;
        }
        $percent = trim((string) $percent);

        return preg_match('/^(?:\d+)(?:\.\d{1,3})?$/', $percent) === 1
            && bccomp($percent, '0', 3) >= 0
            && bccomp($percent, '100', 3) <= 0;
    }

    private function decimal(string $value, int $scale): string
    {
        return bcadd($value, '0', $scale);
    }
}
