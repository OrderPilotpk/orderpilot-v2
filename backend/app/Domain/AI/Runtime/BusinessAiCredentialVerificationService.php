<?php

namespace App\Domain\AI\Runtime;

use App\Models\Business;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use Illuminate\Support\Facades\Http;

final class BusinessAiCredentialVerificationService
{
    public function __construct(private readonly BusinessAiCredentialResolver $credentials, private readonly AiConfigurationAuditService $audit) {}

    public function verify(Business $business, ?string $actorId = null): BusinessAiCredential
    {
        $credential = $business->aiCredential()->firstOrFail();
        $key = $this->credentials->resolve($business);
        try {
            $response = Http::timeout(10)->withHeaders(['x-goog-api-key' => $key, 'Accept' => 'application/json'])
                ->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 1]);
            $valid = $response->successful();
        } catch (\Throwable) {
            $valid = false;
        }
        $credential->forceFill(['status' => $valid ? BusinessAiCredential::STATUS_VALID : BusinessAiCredential::STATUS_INVALID, 'verified_at' => $valid ? now() : null])->save();
        $setting = $business->aiSetting()->firstOrNew(['business_id' => $business->id]);
        $setting->forceFill([
            'provider' => BusinessAiSetting::PROVIDER_GEMINI,
            'provider_mode' => $setting->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            'connection_status' => $valid ? BusinessAiSetting::CONNECTION_CONNECTED : BusinessAiSetting::CONNECTION_ERROR,
            'last_verified_at' => now(),
        ])->save();
        $this->audit->record($valid ? 'byok_credential_verified' : 'byok_credential_verification_failed', $business->id, $actorId, 'SuperAdmin connection test', null, ['status' => $credential->status]);
        if (! $valid) {
            throw new \RuntimeException('Gemini rejected the configured business credential.');
        }

        return $credential->fresh();
    }
}
