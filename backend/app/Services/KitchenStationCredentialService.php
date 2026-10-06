<?php

namespace App\Services;

use App\Models\KitchenStation;
use Illuminate\Support\Str;

class KitchenStationCredentialService
{
    public const PAIRING_TTL_MINUTES = 5;
    public const CREDENTIAL_TTL_DAYS = 30;

    private const PAIRING_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function generatePairingCode(KitchenStation $station): string
    {
        $code = '';
        $max = strlen(self::PAIRING_ALPHABET) - 1;
        for ($index = 0; $index < 8; $index++) {
            $code .= self::PAIRING_ALPHABET[random_int(0, $max)];
        }

        $station->update([
            'pairing_code_digest' => $this->digest($code),
            'pairing_expires_at' => now()->addMinutes(self::PAIRING_TTL_MINUTES),
        ]);

        return $code;
    }

    /** @return array{station: KitchenStation, credential: string} */
    public function pair(string $pairingCode): array
    {
        $station = KitchenStation::query()
            ->where('pairing_code_digest', $this->digest($this->normalizePairingCode($pairingCode)))
            ->whereNotNull('pairing_expires_at')
            ->where('pairing_expires_at', '>', now())
            ->whereNull('revoked_at')
            ->with('business')
            ->first();

        if (! $station || ! $station->business || ! $this->businessIsActive($station->business)) {
            throw new \InvalidArgumentException('INVALID_PAIRING_CODE');
        }

        $credential = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $station->update([
            'credential_hash' => $this->digest($credential),
            'credential_expires_at' => now()->addDays(self::CREDENTIAL_TTL_DAYS),
            'pairing_code_digest' => null,
            'pairing_expires_at' => null,
            'paired_at' => now(),
            'revoked_at' => null,
        ]);

        return ['station' => $station->fresh('business'), 'credential' => $credential];
    }

    public function digest(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    public function normalizePairingCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Z0-9]/i', '', $code) ?? '');
    }

    private function businessIsActive($business): bool
    {
        return $business->is_active && in_array($business->approval_status ?? 'approved', ['approved', null], true);
    }
}
