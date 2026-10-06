<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiSpeechToTextClient;
use App\Domain\AI\Data\AiSpeechTranscription;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Models\AiProviderCall;
use App\Models\BusinessAiSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class GeminiSpeechToTextClient implements AiSpeechToTextClient
{
    private ?BusinessAiCredentialResolver $credentialResolver;
    private string $model;

    public function __construct(
        ?BusinessAiCredentialResolver $credentialResolver = null,
        ?string $model = null
    ) {
        $this->credentialResolver = $credentialResolver ?? app(BusinessAiCredentialResolver::class);
        $this->model = $model ?? (string) config('ai.models.gemini', 'gemini-1.5-flash');
    }

    public function transcribe(
        string $audioBase64,
        string $mimeType = 'audio/ogg',
        ?AiProviderCallContext $meteringContext = null
    ): AiSpeechTranscription {
        if (empty(trim($audioBase64))) {
            throw new InvalidArgumentException('Gemini BYOK speech transcription requires non-empty audio base64 payload.');
        }

        if ($meteringContext === null || empty($meteringContext->businessId)) {
            throw new InvalidArgumentException('BYOK Gemini speech transcription requires meteringContext with valid businessId.');
        }

        if ($meteringContext->providerMode !== BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            throw new RuntimeException('GeminiSpeechToTextClient may only be used for business_api provider mode.');
        }

        $activeApiKey = $this->credentialResolver->resolve($meteringContext->businessId);

        $startedAt = Carbon::now();
        $startTime = microtime(true);

        $call = AiProviderCall::create([
            'business_id' => $meteringContext->businessId,
            'ai_run_id' => $meteringContext->aiRunId,
            'conversation_id' => $meteringContext->conversationId,
            'provider' => 'gemini',
            'call_type' => 'speech_to_text',
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            'requested_model' => $this->model,
            'actual_model' => $this->model,
            'status' => AiProviderCall::STATUS_PREPARED,
            'metering_state' => AiProviderCall::METERING_STATE_PREPARED,
            'cost_status' => 'pending',
            'started_at' => $startedAt,
        ]);

        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$activeApiKey}";

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data' => $audioBase64,
                            ],
                        ],
                        [
                            'text' => 'Please transcribe the audio accurately into verbatim text. Return ONLY the transcription with no additional markdown, conversation, or commentary.',
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.0,
            ],
        ];

        try {
            $response = Http::withHeaders(['Content-Type' => 'application/json'])
                ->post($endpoint, $payload);

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $completedAt = Carbon::now();

            if (! $response->successful()) {
                $status = $response->status();
                if ($status === 400 || $status === 401 || $status === 403) {
                    $this->credentialResolver->markInvalid($meteringContext->businessId);
                }

                $errorText = $response->body();
                $call->update([
                    'status' => 'failed',
                    'http_status' => $status,
                    'provider_error_message' => $errorText,
                    'latency_ms' => $latencyMs,
                    'metering_state' => 'finalized',
                    'completed_at' => $completedAt,
                ]);

                throw new RuntimeException("BYOK Gemini Speech-to-Text failed with status {$status}: {$errorText}");
            }

            $body = $response->json();
            $transcriptText = trim($body['candidates'][0]['content']['parts'][0]['text'] ?? '');

            if (empty($transcriptText)) {
                $call->update([
                    'status' => 'failed',
                    'http_status' => 200,
                    'provider_error_message' => 'Empty transcription candidate returned from Gemini',
                    'latency_ms' => $latencyMs,
                    'metering_state' => 'finalized',
                    'completed_at' => $completedAt,
                ]);

                throw new RuntimeException('Gemini BYOK returned empty transcript.');
            }

            $call->update([
                'status' => 'success',
                'http_status' => 200,
                'latency_ms' => $latencyMs,
                'metering_state' => 'finalized',
                'completed_at' => $completedAt,
            ]);

            return new AiSpeechTranscription(
                text: $transcriptText,
                provider: 'gemini',
                model: $this->model,
                latencyMs: $latencyMs,
                requestId: $meteringContext->aiRunId
            );

        } catch (\Throwable $e) {
            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $completedAt = Carbon::now();

            if (! isset($response) || ! $response->successful()) {
                $call->update([
                    'status' => 'failed',
                    'provider_error_message' => $e->getMessage(),
                    'latency_ms' => $latencyMs,
                    'metering_state' => 'finalized',
                    'completed_at' => $completedAt,
                ]);
            }

            throw $e;
        }
    }
}
