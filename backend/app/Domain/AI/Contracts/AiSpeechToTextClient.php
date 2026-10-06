<?php

namespace App\Domain\AI\Contracts;

use App\Domain\AI\Data\AiSpeechTranscription;
use App\Domain\AI\Metering\AiProviderCallContext;

interface AiSpeechToTextClient
{
    public function transcribe(
        string $audioBase64,
        string $mimeType = 'audio/ogg',
        ?AiProviderCallContext $meteringContext = null
    ): AiSpeechTranscription;
}
