<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\BusinessAiSetting;
use RuntimeException;

class ModeAwareAiLlmClient implements AiLlmClient
{
    public function __construct(
        private readonly BedrockLlmClient $bedrockClient,
        private readonly GeminiLlmClient $geminiClient,
    ) {}

    public function getModel(): string
    {
        return $this->bedrockClient->getModel();
    }

    public function generateContent(
        array $messages,
        array $tools = [],
        ?string $systemInstruction = null,
        ?AiProviderCallContext $meteringContext = null,
    ): AiLlmResponse {
        if ($meteringContext === null) {
            throw new AiMeteringUnavailableException();
        }

        $providerMode = $meteringContext->providerMode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            return $this->geminiClient->generateContent($messages, $tools, $systemInstruction, $meteringContext);
        }

        if ($providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED) {
            $isVoice = ($meteringContext !== null && isset($meteringContext->inputModality) && $meteringContext->inputModality === 'voice') || $this->containsAudioPart($messages);

            if ($isVoice) {
                // Transitional managed voice route -> platform Gemini
                // Use the Gemini transitionalVoiceModel instead of the Bedrock model
                $voiceModel = $meteringContext->transitionalVoiceModel ?: $this->geminiClient->getModel();
                $voiceContext = $meteringContext->withRequestedModel($voiceModel);

                return $this->geminiClient->generateContent($messages, $tools, $systemInstruction, $voiceContext);
            }

            // Managed text/tool route -> AWS Bedrock
            // Critical requirement: Bedrock failures MUST fail closed and NEVER retry using Gemini.
            return $this->bedrockClient->generateContent($messages, $tools, $systemInstruction, $meteringContext);
        }

        throw new RuntimeException("Unsupported AI provider mode: {$providerMode}");
    }

    /**
     * Inspect canonical AiMessage DTOs for audio parts.
     *
     * @param array<int, AiMessage> $messages
     */
    private function containsAudioPart(array $messages): bool
    {
        foreach ($messages as $msg) {
            if (! $msg instanceof AiMessage) {
                continue;
            }

            foreach ($msg->parts as $part) {
                if ($part instanceof AiMessagePart && $part->type === 'audio') {
                    return true;
                }
            }
        }

        return false;
    }
}
