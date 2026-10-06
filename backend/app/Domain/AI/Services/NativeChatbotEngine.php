<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Clients\GeminiSpeechToTextClient;
use App\Domain\AI\Clients\ModeAwareAiSpeechToTextClient;
use App\Domain\AI\Clients\SageMakerSpeechToTextClient;
use App\Domain\AI\Contracts\AiSpeechToTextClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Pricing\AiPricingVersionResolver;
use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Runtime\BusinessApiRuntimeNotEnabledException;
use App\Enums\BusinessType;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessProfileService;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NativeChatbotEngine implements ChatbotEngine
{
    public function __construct(
        private readonly AgentRuntime $runtime,
        private readonly AiProfileResolver $profileResolver,
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService,
        private readonly BusinessProfileService $businessProfileService = new BusinessProfileService,
        private readonly ConversationStateSnapshotService $stateSnapshotService = new ConversationStateSnapshotService,
        private readonly EffectiveCapabilitiesResolver $capabilitiesResolver = new EffectiveCapabilitiesResolver,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder,
        private readonly SystemPromptComposer $promptComposer = new SystemPromptComposer,
        private readonly ConversationSessionManager $sessionManager = new ConversationSessionManager,
        private readonly BusinessAiRuntimePolicyResolver $runtimePolicy = new BusinessAiRuntimePolicyResolver(new AiPricingVersionResolver),
        private readonly CustomerLanguageResolver $languageResolver = new CustomerLanguageResolver,
        private readonly AiSpeechToTextClient $speechClient = new ModeAwareAiSpeechToTextClient(
            new SageMakerSpeechToTextClient,
            new GeminiSpeechToTextClient
        )
    ) {}

    public function respond(Conversation $conversation, Message $incomingMessage, array $options = []): array
    {
        $isDiagnosticReadOnly = ! empty($options['diagnostic_read_only'])
            || ! empty($incomingMessage->metadata['is_diagnostic'])
            || ! empty($incomingMessage->metadata['diagnostic_read_only']);

        // 0. Intercept deterministic session reset commands before LLM execution
        if ($this->sessionManager->isResetCommand($incomingMessage->content)) {
            return $this->sessionManager->handleResetCommand($conversation, $incomingMessage);
        }

        // 1. Ensure conversation session boundary is active and non-stale (idle rollover)
        $this->sessionManager->ensureActiveSession($conversation, $incomingMessage, $isDiagnosticReadOnly);

        $requestId = (string) Str::uuid();
        $business = $conversation->business;
        if ($business) {
            $business->refresh();
        }
        $customer = $conversation->customer;
        $businessId = (string) $business->id;

        $vertical = $business->type instanceof BusinessType
            ? $business->type->value
            : (string) $business->type;

        // Resolve vertical AI profile and filter through physical business capabilities
        $profile = $this->profileResolver->resolve($business);
        $profileTools = $profile->getAllowedTools($business);
        $allowedTools = $this->capabilitiesResolver->filterAllowedTools($business, $profileTools);

        if ($isDiagnosticReadOnly) {
            // Strip all mutating tools in diagnostic mode
            $mutatingTools = [
                'Add_To_Cart',
                'Add_Deal_To_Cart',
                'Update_Quantity',
                'Update_Cart_Addons',
                'Remove_From_Cart',
                'Create_Order',
            ];
            $allowedTools = array_values(array_filter($allowedTools, fn ($t) => ! in_array($t, $mutatingTools, true)));
        }

        // Derive greeting state deterministically from conversation metadata / lifecycle
        $alreadyGreeted = $this->grounder->isAlreadyGreeted($conversation);

        // 2. Dialogue History (up to 10 previous messages belonging strictly to CURRENT session)
        $sessionStart = $this->sessionManager->getSessionStartedAt($conversation);
        $historyQuery = $conversation->messages()
            ->where('id', '!=', $incomingMessage->id)
            ->where(function ($q) {
                $q->whereNull('metadata->is_diagnostic')
                    ->orWhere('metadata->is_diagnostic', false);
            });

        if ($sessionStart) {
            $historyQuery->where('created_at', '>=', $sessionStart);
        }

        $recentMessages = $historyQuery
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->reverse()
            ->map(fn (Message $m) => $this->sanitizeMessageForAiHistory($m))
            ->values()
            ->all();

        $runtimeSelection = $this->runtimePolicy->resolve($business);

        $isAudioMessage = strtolower((string) $incomingMessage->message_type) === 'audio'
            || ! empty($incomingMessage->metadata['audio_base64'])
            || ! empty($incomingMessage->metadata['voice_file_path'])
            || ! empty($incomingMessage->metadata['media_path'])
            || ! empty($incomingMessage->metadata['file_path']);

        if ($isAudioMessage && ! $business->hasFeature('voice_ordering')) {
            Log::info("Voice ordering feature disabled for business {$businessId}.");

            $aiLangs = $business->metadata['ai_languages'] ?? null;
            $targetLanguage = $options['target_language']
                ?? $this->languageResolver->resolve((string) $incomingMessage->content, $aiLangs);

            $fallbackReply = match (strtolower($targetLanguage)) {
                CustomerLanguageResolver::LANG_URDU => 'معذرت! اس اسٹور کے لیے وائس نوٹ آرڈر پروسیسنگ غیر فعال ہے۔ براہ کرم اپنا آرڈر ٹیکسٹ میسج کے طور پر بھیجیں۔',
                CustomerLanguageResolver::LANG_SINDHI => 'معذرت! هن اسٽور لاءِ وائيس نوٽ آرڊر پروسيسنگ غير فعال آهي. مهرباني ڪري پنهنجو آرڊر ٽيڪسٽ پيغام طور موڪليو.',
                CustomerLanguageResolver::LANG_ROMAN_URDU => 'Maazrat! Iss store ke liye voice note order processing disabled hai. Please apna order text message ke tor par bhejein.',
                default => 'Maazrat! Voice note order processing is disabled for this store. Please send your order as a typed text message.',
            };

            return [
                'success' => true,
                'status_code' => 200,
                'raw_body' => null,
                'request_id' => $requestId,
                'reply' => $fallbackReply,
                'handoff_required' => false,
                'intent' => 'general',
                'confidence' => 0.9,
                'used_tools' => [],
                'provider' => 'none',
                'model' => 'none',
                'tool_traces' => [],
                'target_language' => $targetLanguage,
                'question_echo_removed' => false,
                'quality_repair_attempted' => false,
                'quality_repair_succeeded' => false,
                'quality_failure_reason' => null,
                'quality_degraded' => false,
            ];
        }

        $startTime = microtime(true);
        $aiRun = $this->logAiRun(
            $businessId,
            (string) $conversation->id,
            (string) $incomingMessage->id,
            $requestId,
            'running',
            0,
        );

        try {
            $effectiveIncomingText = (string) $incomingMessage->content;
            $audioBase64 = null;
            $audioMimeType = 'audio/ogg';

            if ($isAudioMessage) {
                $audioBase64 = $incomingMessage->metadata['audio_base64'] ?? null;
                $audioMimeType = $incomingMessage->metadata['audio_mime_type'] ?? 'audio/ogg';
                $voiceFilePath = $incomingMessage->metadata['voice_file_path']
                    ?? $incomingMessage->metadata['media_path']
                    ?? $incomingMessage->metadata['file_path']
                    ?? null;

                if (empty($audioBase64) && ! empty($voiceFilePath) && file_exists($voiceFilePath)) {
                    try {
                        $audioBase64 = base64_encode(file_get_contents($voiceFilePath));
                    } catch (\Throwable $e) {
                        Log::warn('Failed to read voice file contents for AI runtime: '.$e->getMessage());
                    }
                }

                if (! empty($audioBase64)) {
                    $speechMeteringContext = new AiProviderCallContext(
                        $businessId,
                        (string) $aiRun->id,
                        (string) $conversation->id,
                        $runtimeSelection->providerMode,
                        null,
                        null,
                        $runtimeSelection->requestedModel,
                        $runtimeSelection->transitionalVoiceModel
                    );

                    // Perform Speech-to-Text transcription BEFORE language resolution and AgentRuntime
                    $transcription = $this->speechClient->transcribe($audioBase64, $audioMimeType, $speechMeteringContext);
                    $effectiveIncomingText = $transcription->text;

                    // Persist non-sensitive voice processing metadata
                    $meta = $incomingMessage->metadata ?? [];
                    $meta['voice_transcript'] = $effectiveIncomingText;
                    $meta['voice_transcription_provider'] = $transcription->provider;
                    $meta['voice_transcription_model'] = $transcription->model;
                    if ($transcription->detectedLanguage !== null) {
                        $meta['voice_transcription_language'] = $transcription->detectedLanguage;
                    }
                    $meta['voice_transcription_latency_ms'] = $transcription->latencyMs;
                    $incomingMessage->metadata = $meta;
                    $incomingMessage->save();
                }
            }

            // Resolve target response language strictly from TRANSCRIPT / effective incoming text
            $aiLangs = $business->metadata['ai_languages'] ?? null;
            $targetLanguage = $options['target_language']
                ?? $this->languageResolver->resolve($effectiveIncomingText, $aiLangs);
            $options['target_language'] = $targetLanguage;

            // Compose Authoritative System Instruction Prompt via Modular Prompt Composer
            $systemInstruction = $this->promptComposer->compose(
                $business,
                $conversation,
                $incomingMessage,
                $profile,
                $allowedTools,
                $options
            );

            $context = [
                'business_id' => $businessId,
                'business_name' => (string) $business->name,
                'vertical' => $vertical,
                'conversation_id' => (string) $conversation->id,
                'customer_id' => (string) ($customer?->id ?? ''),
                'customer_name' => (string) ($customer?->name ?? ''),
                'incoming_text' => $effectiveIncomingText,
                'incoming_message_id' => (string) $incomingMessage->id,
                'audio_base64' => null, // Managed Bedrock receives TEXT transcript and NO audio part
                'audio_mime_type' => $audioMimeType,
                'diagnostic_read_only' => $isDiagnosticReadOnly,
                'trusted_programmatic_context' => ! empty($options['trusted_programmatic_context']) && $options['trusted_programmatic_context'] === true,
                'target_language' => $targetLanguage,
            ];

            $result = $this->runtime->run(
                $systemInstruction,
                $recentMessages,
                $effectiveIncomingText,
                $context,
                $allowedTools,
                new AiProviderCallContext($businessId, (string) $aiRun->id, (string) $conversation->id, $runtimeSelection->providerMode, null, null, $runtimeSelection->requestedModel, $runtimeSelection->transitionalVoiceModel)
            );

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);

            $aiRun->update([
                'status' => 'completed',
                'latency_ms' => $latencyMs,
                'error_message' => null,
                'intent' => $result['intent'],
                'confidence' => $result['confidence'],
                'used_tools' => $result['used_tools'],
            ]);

            // Record tool calls with precise status & redacted inputs/outputs (P0-51)
            if (! empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    $toolName = (string) ($trace['tool'] ?? '');
                    $isError = ! empty($trace['result']['error']);
                    AiToolCall::create([
                        'ai_run_id' => $aiRun->id,
                        'tool_name' => $toolName,
                        'status' => $isError ? 'failed' : 'success',
                        'input' => SensitiveDataRedactor::redactArray($trace['args'] ?? []),
                        'output' => SensitiveDataRedactor::redactArray($trace['result'] ?? []),
                    ]);
                }
            } else {
                foreach ($result['used_tools'] as $toolName) {
                    AiToolCall::create([
                        'ai_run_id' => $aiRun->id,
                        'tool_name' => (string) $toolName,
                        'status' => 'success',
                    ]);
                }
            }

            // Post-process Strict Short Mode (P0-65) - Enforce max 1 question mark
            $reply = $result['reply'] ?? '';
            $aiLength = $business->metadata['ai_response_length'] ?? 'balanced';
            if ($aiLength === 'short' && substr_count($reply, '?') > 1) {
                // Keep only up to the first question mark
                $qPos = strpos($reply, '?');
                if ($qPos !== false) {
                    $firstPart = substr($reply, 0, $qPos + 1);
                    $reply = trim($firstPart);
                }
            }

            // Record greeting state on successful AI response if not already greeted (and not in diagnostic read-only mode)
            if (! empty($reply) && ! $alreadyGreeted && ! $isDiagnosticReadOnly) {
                $this->grounder->recordGreeting($conversation);
            }

            return [
                'success' => true,
                'status_code' => $result['http_status'] ?? 200,
                'raw_body' => null,
                'request_id' => $requestId,
                'reply' => $reply,
                'handoff_required' => (bool) ($result['handoff_required'] ?? false),
                'intent' => $result['intent'] ?? null,
                'confidence' => $result['confidence'] ?? null,
                'used_tools' => $result['used_tools'] ?? [],
                'provider' => $result['provider'] ?? 'unknown',
                'model' => $result['model'] ?? 'unknown',
                'tool_traces' => $result['tool_traces'] ?? [],
                'target_language' => $result['target_language'] ?? $targetLanguage,
                'question_echo_removed' => (bool) ($result['question_echo_removed'] ?? false),
                'quality_repair_attempted' => (bool) ($result['quality_repair_attempted'] ?? false),
                'quality_repair_succeeded' => (bool) ($result['quality_repair_succeeded'] ?? false),
                'quality_failure_reason' => $result['quality_failure_reason'] ?? null,
                'quality_degraded' => (bool) ($result['quality_degraded'] ?? false),
            ];

        } catch (\Throwable $e) {
            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $sanitizedError = SensitiveDataRedactor::redact($e->getMessage());
            $sanitizedTrace = SensitiveDataRedactor::redact($e->getTraceAsString());

            Log::error('Exception in NativeChatbotEngine: '.$sanitizedError, [
                'request_id' => $requestId,
                'trace' => $sanitizedTrace,
            ]);

            $aiRun->update([
                'status' => 'failed',
                'latency_ms' => $latencyMs,
                'error_message' => $sanitizedError,
            ]);

            return [
                'success' => false,
                'error' => $sanitizedError,
                'error_code' => match (true) {
                    $e instanceof BusinessApiCredentialRequiredException => BusinessApiCredentialRequiredException::ERROR_CODE,
                    $e instanceof BusinessApiRuntimeNotEnabledException => BusinessApiRuntimeNotEnabledException::ERROR_CODE,
                    $e instanceof AiSpendAuthorizationDeniedException && $e->result->reason === 'billing_configuration_required' => 'billing_configuration_required',
                    $e instanceof AiMeteringUnavailableException => AiMeteringUnavailableException::ERROR_CODE,
                    $e instanceof AiProviderAttemptFinalizationException => AiProviderAttemptFinalizationException::ERROR_CODE,
                    default => null,
                },
                'status_code' => null,
                'raw_body' => null,
            ];
        }
    }

    private function logAiRun(
        string $businessId,
        string $conversationId,
        string $messageId,
        string $requestId,
        string $status,
        int $latencyMs,
        ?string $errorMessage = null,
        ?string $intent = null,
        ?float $confidence = null,
        ?array $usedTools = null
    ): AiRun {
        return AiRun::create([
            'business_id' => $businessId,
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'request_id' => $requestId,
            'status' => $status,
            'intent' => $intent,
            'confidence' => $confidence,
            'used_tools' => $usedTools,
            'latency_ms' => $latencyMs,
            'error_message' => $errorMessage,
        ]);
    }

    private function checkOperatingStatus(Business $business): array
    {
        return $this->operatingHoursService->resolve($business);
    }

    private function sanitizeMessageForAiHistory(Message $m): array
    {
        $role = in_array($m->sender_type, ['customer', 'client'], true) ? 'customer' : 'assistant';
        $type = strtolower((string) $m->message_type);

        if ($type === 'image') {
            return ['role' => $role, 'text' => '[Menu flyer image sent to customer]'];
        }

        if ($type === 'document') {
            return ['role' => $role, 'text' => '[Menu flyer document sent to customer]'];
        }

        if ($type === 'audio') {
            return ['role' => $role, 'text' => '[Voice message]'];
        }

        if ($type === 'video') {
            return ['role' => $role, 'text' => '[Video message]'];
        }

        if ($type === 'system_event') {
            return ['role' => $role, 'text' => '[System notification]'];
        }

        $text = (string) $m->content;

        // Defensively sanitize any presigned S3 URLs or private storage URLs from text messages
        if (str_contains($text, 'X-Amz-Signature') || str_contains($text, 'X-Amz-Credential') || str_contains($text, 'orderpilot-media-')) {
            $text = preg_replace('/https?:\/\/[^\s]*orderpilot-media-[^\s]*/i', '[Menu flyer image]', $text);
            $text = preg_replace('/https?:\/\/[^\s]*X-Amz-Signature=[^\s]*/i', '[Menu flyer image]', $text);
            $text = trim(preg_replace('/\n\s*\n/', "\n", $text));
            if (empty($text)) {
                $text = '[Menu flyer image sent to customer]';
            }
        }

        return [
            'role' => $role,
            'text' => $text,
        ];
    }
}
