<?php

namespace App\Domain\AI\Runtime;

use App\Models\Business;
use App\Models\BusinessAiCredential;

class BusinessAiCredentialResolver
{
    /**
     * Resolve the decrypted Gemini API key for the given business.
     * Decrypted strictly at the point of runtime use and never exposed outside the client boundary.
     *
     * @throws BusinessApiCredentialRequiredException
     */
    public function resolve(Business|string $business): string
    {
        $businessId = $business instanceof Business ? $business->id : (string) $business;

        $credential = BusinessAiCredential::query()
            ->where('business_id', $businessId)
            ->where('provider', BusinessAiCredential::PROVIDER_GEMINI)
            ->first();

        if (! $credential) {
            throw new BusinessApiCredentialRequiredException();
        }

        if (in_array($credential->status, [BusinessAiCredential::STATUS_REVOKED, BusinessAiCredential::STATUS_INVALID], true)) {
            throw new BusinessApiCredentialRequiredException();
        }

        $secret = $credential->encrypted_secret;
        if (! is_string($secret) || trim($secret) === '') {
            throw new BusinessApiCredentialRequiredException();
        }

        return trim($secret);
    }

    /**
     * Check whether a valid, usable business credential exists without exposing it.
     */
    public function hasValidCredential(Business|string $business): bool
    {
        $businessId = $business instanceof Business ? $business->id : (string) $business;

        $credential = BusinessAiCredential::query()
            ->where('business_id', $businessId)
            ->where('provider', BusinessAiCredential::PROVIDER_GEMINI)
            ->first();

        if (! $credential) {
            return false;
        }

        if (in_array($credential->status, [BusinessAiCredential::STATUS_REVOKED, BusinessAiCredential::STATUS_INVALID], true)) {
            return false;
        }

        $secret = $credential->encrypted_secret;

        return is_string($secret) && trim($secret) !== '';
    }

    /**
     * Mark the Gemini credential for the given business as invalid.
     * Safe and idempotent under concurrent execution.
     */
    public function markInvalid(Business|string $business): void
    {
        $businessId = $business instanceof Business ? $business->id : (string) $business;

        BusinessAiCredential::query()
            ->where('business_id', $businessId)
            ->where('provider', BusinessAiCredential::PROVIDER_GEMINI)
            ->whereNotIn('status', [BusinessAiCredential::STATUS_REVOKED, BusinessAiCredential::STATUS_INVALID])
            ->update([
                'status' => BusinessAiCredential::STATUS_INVALID,
            ]);
    }
}
