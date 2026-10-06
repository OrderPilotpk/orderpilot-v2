<?php

namespace App\Domain\AI\Clients;

use App\Domain\AI\Contracts\AiSpeechToTextClient;
use App\Domain\AI\Data\AiSpeechTranscription;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\AiProviderCall;
use Aws\SageMakerRuntime\SageMakerRuntimeClient;
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;

class SageMakerSpeechToTextClient implements AiSpeechToTextClient
{
    private ?SageMakerRuntimeClient $client;
    private string $endpoint;
    private string $model;
    private string $region;

    public function __construct(
        ?SageMakerRuntimeClient $client = null,
        ?string $endpoint = null,
        ?string $model = null,
        ?string $region = null
    ) {
        $this->client = $client;
        $this->endpoint = $endpoint ?? (string) config('ai.speech.sagemaker.endpoint', 'orderpilot-voice-asr-staging');
        $this->model = $model ?? (string) config('ai.speech.sagemaker.model', 'omniASR_CTC_300M_v2');
        $this->region = $region ?? (string) config('ai.speech.sagemaker.region', config('filesystems.disks.s3.region', 'ap-south-1'));
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function transcribe(
        string $audioBase64,
        string $mimeType = 'audio/ogg',
        ?AiProviderCallContext $meteringContext = null
    ): AiSpeechTranscription {
        if (empty(trim($audioBase64))) {
            throw new InvalidArgumentException('SageMaker speech transcription requires non-empty audio base64 payload.');
        }

        $decoded = base64_decode($audioBase64, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64 encoding for audio payload.');
        }

        $startedAt = Carbon::now();
        $startTime = microtime(true);

        $call = null;
        if ($meteringContext && $meteringContext->businessId) {
            $call = AiProviderCall::create([
                'business_id' => $meteringContext->businessId,
                'ai_run_id' => $meteringContext->aiRunId,
                'conversation_id' => $meteringContext->conversationId,
                'provider' => 'sagemaker',
                'call_type' => 'speech_to_text',
                'provider_mode' => 'managed',
                'requested_model' => $this->model,
                'actual_model' => $this->model,
                'status' => AiProviderCall::STATUS_PREPARED,
                'metering_state' => AiProviderCall::METERING_STATE_PREPARED,
                'cost_status' => 'unresolved',
                'started_at' => $startedAt,
            ]);
        }

        try {
            $client = $this->getClient();
            $payload = json_encode([
                'audio_base64' => $audioBase64,
                'mime_type' => $mimeType,
            ]);

            $result = $client->invokeEndpoint([
                'EndpointName' => $this->endpoint,
                'ContentType' => 'application/json',
                'Accept' => 'application/json',
                'Body' => $payload,
            ]);

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $completedAt = Carbon::now();

            $responseBody = (string) $result->get('Body');
            $data = json_decode($responseBody, true);

            if (! is_array($data) || empty($data['text']) || ! is_string($data['text'])) {
                throw new RuntimeException('SageMaker ASR returned invalid or empty transcription response shape.');
            }

            $transcriptText = trim($data['text']);
            if (empty($transcriptText)) {
                throw new RuntimeException('SageMaker ASR returned empty transcript.');
            }

            $model = $data['model'] ?? $this->model;
            $durationSeconds = isset($data['duration_seconds']) ? (float) $data['duration_seconds'] : null;
            $chunkCount = isset($data['chunk_count']) ? (int) $data['chunk_count'] : null;
            $detectedLanguage = isset($data['detected_language']) ? (string) $data['detected_language'] : null;

            if ($call) {
                $call->update([
                    'status' => 'success',
                    'actual_model' => $model,
                    'http_status' => 200,
                    'latency_ms' => $latencyMs,
                    'metering_state' => 'finalized',
                    'cost_status' => 'unresolved',
                    'pricing_error' => 'Infrastructure-based SageMaker capacity allocation pending',
                    'raw_usage_metadata' => array_filter([
                        'audio_seconds' => $durationSeconds,
                        'chunk_count' => $chunkCount,
                    ], fn ($v) => $v !== null),
                    'completed_at' => $completedAt,
                ]);
            }

            return new AiSpeechTranscription(
                text: $transcriptText,
                provider: 'sagemaker',
                model: $model,
                detectedLanguage: $detectedLanguage,
                durationSeconds: $durationSeconds,
                latencyMs: $latencyMs,
                requestId: $meteringContext?->aiRunId,
                chunkCount: $chunkCount
            );

        } catch (\Throwable $e) {
            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $completedAt = Carbon::now();

            if ($call) {
                $call->update([
                    'status' => 'failed',
                    'provider_error_message' => $e->getMessage(),
                    'latency_ms' => $latencyMs,
                    'metering_state' => 'finalized',
                    'cost_status' => 'unresolved',
                    'pricing_error' => 'Infrastructure-based SageMaker capacity allocation pending',
                    'completed_at' => $completedAt,
                ]);
            }

            throw new RuntimeException("SageMaker Speech-to-Text failed: {$e->getMessage()}", 0, $e);
        }
    }

    private function getClient(): SageMakerRuntimeClient
    {
        if ($this->client === null) {
            $this->client = new SageMakerRuntimeClient([
                'region' => $this->region,
                'version' => 'latest',
            ]);
        }

        return $this->client;
    }
}
