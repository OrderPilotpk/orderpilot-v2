<?php

namespace App\Domain\AI\Runtime;

use App\Models\Business;
use App\Models\BusinessAiSetting;

class BusinessEmbeddingSpecResolver
{
    /**
     * Resolve the target embedding specification for a given business.
     *
     * @return array{provider: string, model: string, dimension: int}
     */
    public static function resolveSpec(Business|string $business): array
    {
        $businessId = $business instanceof Business ? $business->id : (string) $business;
        $setting = BusinessAiSetting::where('business_id', $businessId)->first();
        $mode = $setting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        if ($mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return [
                'provider' => 'gemini',
                'model' => 'gemini-embedding-001',
                'dimension' => 768,
            ];
        }

        return [
            'provider' => 'bedrock',
            'model' => 'amazon.titan-embed-text-v2:0',
            'dimension' => 1024,
        ];
    }
}
