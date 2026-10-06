<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiSpeechToTextClient;
use App\Domain\AI\Data\AiSpeechTranscription;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\BusinessAiSetting;
use RuntimeException;

class ModeAwareAiSpeechToTextClient implements AiSpeechToTextClient
{
    public function __construct(
        private readonly SageMakerSpeechToTextClient $sageMakerClient,
        private readonly GeminiSpeechToTextClient $geminiClient,
    ) {}

    public function transcribe(
        string $audioBase64,
        string $mimeType = 'audio/ogg',
        ?AiProviderCallContext $meteringContext = null
    ): AiSpeechTranscription {
        $providerMode = $meteringContext?->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return $this->geminiClient->transcribe($audioBase64, $mimeType, $meteringContext);
        }

        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED) {
            return $this->sageMakerClient->transcribe($audioBase64, $mimeType, $meteringContext);
        }

        throw new RuntimeException("Unsupported speech-to-text provider mode: {$providerMode}");
    }
}
