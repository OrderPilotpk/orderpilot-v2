<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PlatformSettingsService
{
    public const MANAGED_AI_SERVICE_FEE_KEY = 'ai.managed_service_fee_percent';

    /**
     * Get platform settings array from system_settings table.
     */
    public function getSettings(): array
    {
        $record = DB::table('system_settings')->where('key', 'platform_settings')->first();
        if ($record && ! empty($record->value)) {
            $decoded = json_decode($record->value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Determine whether public self-registration is allowed.
     * Defaults to true if unconfigured or missing.
     */
    public function isPublicSignupAllowed(): bool
    {
        $settings = $this->getSettings();
        $allowed = $settings['general']['allowPublicSignups'] ?? null;

        if ($allowed === null) {
            return true;
        }

        return filter_var($allowed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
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

    public function getTrialDays(): int
    {
        $days = $this->getSettings()['defaults']['trialDays'] ?? 14;

        return is_numeric($days) ? min(365, max(0, (int) $days)) : 14;
    }

    /**
     * The OrderPilot support WhatsApp number as digits only with the country code (the form wa.me links need),
     * or null when none is configured. Set in Platform Settings (SUPPORT_WHATSAPP is the fallback).
     */
    public function getSupportWhatsappDigits(): ?string
    {
        $raw = $this->getSettings()['general']['supportWhatsapp'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            $raw = config('services.support.whatsapp');
        }
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if ($digits === '') {
            return null;
        }
        // A local Pakistani number (0311…) becomes 92311…
        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            $digits = '92'.substr($digits, 1);
        }

        return strlen($digits) >= 10 ? $digits : null;
    }

    /**
     * Get configured support email for platform notifications and error messages.
     * Defaults to 'support@orderpilot.ai'.
     */
    public function getSupportEmail(): string
    {
        $settings = $this->getSettings();
        $email = $settings['general']['supportEmail'] ?? null;
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $email;
        }

        return 'support@orderpilot.ai';
    }

    /**
     * Return the configurable global managed AI service fee percentage.
     * This is configuration only; no billing calculation is performed here.
     */
    public function getManagedAiServiceFeePercent(): ?string
    {
        $record = DB::table('system_settings')->where('key', self::MANAGED_AI_SERVICE_FEE_KEY)->first();
        if (! $record || empty($record->value)) {
            return null;
        }

        $decoded = json_decode($record->value, true);
        $percent = is_array($decoded) ? ($decoded['percent'] ?? null) : $decoded;

        return is_string($percent) || is_numeric($percent) ? (string) $percent : null;
    }
}
