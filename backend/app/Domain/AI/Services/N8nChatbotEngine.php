<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Enums\BusinessType;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class N8nChatbotEngine implements ChatbotEngine
{
    public function __construct(
        private readonly AiToolTokenService $tokenService
    ) {}

    public function respond(Conversation $conversation, Message $incomingMessage): array
    {
        $requestId = (string) Str::uuid();
        $business = $conversation->business;
        $customer = $conversation->customer;
        $businessId = $business->id;

        // 1. Dialogue History (up to 10 previous messages)
        $recentMessages = $conversation->messages()
            ->where('id', '!=', $incomingMessage->id)
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->reverse()
            ->map(function ($m) {
                $role = in_array($m->sender_type, ['customer', 'client']) ? 'customer' : 'assistant';
                return [
                    'role' => $role,
                    'text' => $m->content,
                ];
            })
            ->values()
            ->all();

        // 2. Short-Lived Tool Token (5 minutes TTL)
        $toolToken = $this->tokenService->generateToken($businessId, $conversation->id);

        // 3. Tool Base URL
        $baseUrl = Config::get('app.url', 'http://localhost:8000');
        $toolBaseUrl = rtrim($baseUrl, '/') . '/api/internal/v1/ai/tools';

        // 4. Assemble Payload matching imported n8n workflow canonical contract
        $vertical = $business->type instanceof BusinessType
            ? $business->type->value
            : (string) $business->type;

        $payload = [
            'request_id' => $requestId,
            'business' => [
                'id' => (string) $business->id,
                'name' => (string) $business->name,
                'vertical' => $vertical,
            ],
            'conversation' => [
                'id' => (string) $conversation->id,
                'customer_id' => (string) ($customer?->id ?? ''),
                'language_hint' => 'roman_urdu',
                'summary' => (string) ($conversation->last_message_preview ?? ''),
                'recent_messages' => $recentMessages,
            ],
            'message' => [
                'id' => (string) $incomingMessage->id,
                'text' => (string) $incomingMessage->content,
            ],
            'tool_token' => $toolToken,
            'tool_base_url' => $toolBaseUrl,
        ];

        $n8nUrl = Config::get('services.n8n.chatbot_url', 'https://ebadkhan.app.n8n.cloud/webhook/orderpilot-chat');
        $timeout = (int) Config::get('services.n8n.chatbot_timeout', 20);

        $startTime = microtime(true);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->post($n8nUrl, $payload);

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);

            if (!$response->successful()) {
                Log::error("n8n Chatbot HTTP error: {$response->status()}", [
                    'request_id' => $requestId,
                    'body' => Str::limit($response->body(), 300),
                ]);

                $this->logAiRun($businessId, $conversation->id, $incomingMessage->id, $requestId, 'failed', $latencyMs, 'n8n HTTP error status: ' . $response->status());

                return [
                    'success' => false,
                    'error' => 'n8n_http_error',
                    'status_code' => $response->status(),
                    'raw_body' => $response->body(),
                ];
            }

            $data = $response->json();

            // 5. Strict Response Validation
            if (!$this->validateStrictResponse($data)) {
                Log::warning('n8n Chatbot returned malformed response schema', [
                    'request_id' => $requestId,
                    'data' => $data,
                ]);

                $this->logAiRun($businessId, $conversation->id, $incomingMessage->id, $requestId, 'failed', $latencyMs, 'Malformed response schema from n8n');

                return [
                    'success' => false,
                    'error' => 'malformed_response',
                    'status_code' => $response->status(),
                    'raw_body' => $response->body(),
                    'data' => $data,
                ];
            }

            $usedTools = is_array($data['used_tools'] ?? null) ? $data['used_tools'] : [];
            $intent = $data['intent'] ?? 'general';
            $confidence = isset($data['confidence']) ? (float) $data['confidence'] : 1.0;

            // 6. Transaction Execution Guard (Second-layer validation)
            $requiredMutationTools = [
                'cart_add' => 'Add_To_Cart',
                'cart_update' => 'Update_Quantity',
                'cart_remove' => 'Remove_From_Cart',
                'order_create' => 'Create_Order',
            ];

            if (isset($requiredMutationTools[$intent]) && !in_array($requiredMutationTools[$intent], $usedTools, true)) {
                Log::warning("Transaction execution guard failed: intent '{$intent}' requires '{$requiredMutationTools[$intent]}', but tool was not in used_tools.", [
                    'request_id' => $requestId,
                    'used_tools' => $usedTools,
                ]);

                $this->logAiRun(
                    $businessId,
                    $conversation->id,
                    $incomingMessage->id,
                    $requestId,
                    'failed',
                    $latencyMs,
                    "Transaction execution guard failed: intent '{$intent}' missing required tool '{$requiredMutationTools[$intent]}'",
                    $intent,
                    $confidence,
                    $usedTools
                );

                return [
                    'success' => false,
                    'error' => 'transaction_guard_failed',
                    'status_code' => $response->status(),
                    'raw_body' => $response->body(),
                    'data' => $data,
                ];
            }

            // 7. Record successful AI Run & Tool Calls
            $aiRun = $this->logAiRun(
                $businessId,
                $conversation->id,
                $incomingMessage->id,
                $requestId,
                'completed',
                $latencyMs,
                null,
                $intent,
                $confidence,
                $usedTools
            );

            foreach ($usedTools as $toolName) {
                AiToolCall::create([
                    'ai_run_id' => $aiRun->id,
                    'tool_name' => (string) $toolName,
                    'status' => 'success',
                ]);
            }

            return [
                'success' => true,
                'status_code' => $response->status(),
                'raw_body' => $response->body(),
                'request_id' => $data['request_id'] ?? $requestId,
                'reply' => trim($data['reply']),
                'handoff_required' => (bool) ($data['handoff_required'] ?? false),
                'intent' => $intent,
                'confidence' => $confidence,
                'used_tools' => $usedTools,
            ];

        } catch (\Throwable $e) {
            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            Log::error('Exception contacting n8n Chatbot', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);

            $this->logAiRun($businessId, $conversation->id, $incomingMessage->id, $requestId, 'failed', $latencyMs, $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'status_code' => null,
                'raw_body' => null,
            ];
        }
    }

    private function validateStrictResponse(?array $data): bool
    {
        if (!$data || !is_array($data)) {
            return false;
        }

        // Required fields: reply, handoff_required, intent, confidence
        if (!isset($data['reply']) || !is_string($data['reply']) || trim($data['reply']) === '') {
            return false;
        }

        if (!isset($data['handoff_required']) || !is_bool($data['handoff_required'])) {
            return false;
        }

        if (!isset($data['intent']) || !is_string($data['intent'])) {
            return false;
        }

        if (!isset($data['confidence']) || !is_numeric($data['confidence'])) {
            return false;
        }

        return true;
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
}
