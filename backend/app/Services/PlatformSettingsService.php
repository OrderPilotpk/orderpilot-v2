<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PlatformSettingsService
{
    /**
     * Get platform settings array from system_settings table.
     */
    public function getSettings(): array
    {
        $record = DB::table('system_settings')->where('key', 'platform_settings')->first();
        if ($record && !empty($record->value)) {
            $decoded = json_decode($record->value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Get configured default plan for new signups.
     * Returns 'Starter' | 'Pro' | 'Business', or null if not configured.
     */
    public function getDefaultPlan(): ?string
    {
        $settings = $this->getSettings();
        $plan = $settings['defaults']['defaultPlan'] ?? null;
        if (is_string($plan) && in_array($plan, ['Starter', 'Pro', 'Business'], true)) {
            return $plan;
        }

        return null;
    }
}
