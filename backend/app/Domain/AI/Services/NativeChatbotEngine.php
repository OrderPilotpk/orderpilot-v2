<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Enums\BusinessType;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NativeChatbotEngine implements ChatbotEngine
{
    public function __construct(
        private readonly AgentRuntime $runtime
    ) {}

    public function respond(Conversation $conversation, Message $incomingMessage): array
    {
        $requestId = (string) Str::uuid();
        $business = $conversation->business;
        $customer = $conversation->customer;
        $businessId = (string) $business->id;

        $vertical = $business->type instanceof BusinessType
            ? $business->type->value
            : (string) $business->type;

        // 1. Dialogue History (up to 10 previous messages, excluding diagnostic test messages)
        $recentMessages = $conversation->messages()
            ->where('id', '!=', $incomingMessage->id)
            ->where(function ($q) {
                $q->whereNull('metadata->is_diagnostic')
                  ->orWhere('metadata->is_diagnostic', false);
            })
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->reverse()
            ->map(function ($m) {
                $role = in_array($m->sender_type, ['customer', 'client']) ? 'customer' : 'assistant';
                return [
                    'role' => $role,
                    'text' => (string) $m->content,
                ];
            })
            ->values()
            ->all();

        // 2. System Instructions & Persona
        $systemInstruction = <<<PROMPT
You are OrderPilot AI, the professional WhatsApp assistant for "{$business->name}".

CORE PRINCIPLES:
1. Tone & Style: Mirror customer language naturally (Pakistani Roman Urdu or English). Be polite, warm, and concise (WhatsApp chat style, no unnecessary paragraphs).
2. Business Truth: All items, prices, hours, cart totals, and policies MUST come from tools. Never invent prices, timings, or policies.
3. Customer Response Policy:
   - Greetings & Small Talk: Reply warmly and simply (e.g. "Walaikum Assalam! Kaise hain aap?"). Do NOT call any tools, do not mention carts or order confirmation on simple greetings.
   - Do NOT push or ask to confirm order after every message unless customer specifically initiates checkout.
   - For delays or apologies, keep it natural and friendly (e.g. "Sorry bhai, reply late ho gaya 🙌"). NEVER mention internal systems, technical errors, servers, tools, or APIs.
   - Absolute Grounding on Confirmations: Never invent or promise delivery timing, ETAs, preparation time, courier speed, or guarantees (do NOT say "jald hi deliver ho jayega", "pohanch raha hai", or invent minutes). Confirm strictly with verified tool facts: Order number, items, total amount, and delivery address.
4. Operational Capabilities:
   - Menu & Offerings:
     • When customer asks to browse the menu, sections, or general offerings (e.g. "menu dikhao", "menu me kya hai", "what do you have"), call Browse_Catalog.
     • When customer asks about a specific item (e.g. "Zinger", "Biryani"), call Search_Catalog to verify item and get canonical item_id.
   - Timings & Fees: Use Business_Info for operating hours, address, and delivery fee.
   - FAQs & Policies: Use Search_Knowledge for policies, coverage areas, or halal certification.
   - Cart Management: Use Add_To_Cart, Get_Cart, Update_Quantity, and Remove_From_Cart. For Update_Quantity and Remove_From_Cart, cart_item_id MUST be the authoritative cart_item_id (CartItem UUID) from Get_Cart or Add_To_Cart, NOT the menu_item_id. If unknown, call Get_Cart first. Confirm actions ONLY when the tool returns success with real totals.
   - Confirming Order: When customer explicitly asks to confirm/place order (e.g. "order confirm krdo"), call Create_Order. If delivery address is not known, ask only for the delivery address.
5. Clean Communication: Never expose internal IDs, UUIDs, tools, or APIs. Ask only for missing checkout info.
PROMPT;

        $context = [
            'business_id' => $businessId,
            'business_name' => (string) $business->name,
            'vertical' => $vertical,
            'conversation_id' => (string) $conversation->id,
            'customer_id' => (string) ($customer?->id ?? ''),
            'customer_name' => (string) ($customer?->name ?? ''),
        ];

        $startTime = microtime(true);

        try {
            $result = $this->runtime->run(
                $systemInstruction,
                $recentMessages,
                (string) $incomingMessage->content,
                $context
            );

            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);

            // Record successful AI Run
            $aiRun = $this->logAiRun(
                $businessId,
                (string) $conversation->id,
                (string) $incomingMessage->id,
                $requestId,
                'completed',
                $latencyMs,
                null,
                $result['intent'],
                $result['confidence'],
                $result['used_tools']
            );

            // Record tool calls with precise status
            if (!empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    $toolName = (string) ($trace['tool'] ?? '');
                    $isError = !empty($trace['result']['error']);
                    AiToolCall::create([
                        'ai_run_id' => $aiRun->id,
                        'tool_name' => $toolName,
                        'status' => $isError ? 'failed' : 'success',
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

            return [
                'success' => true,
                'status_code' => $result['http_status'] ?? 200,
                'raw_body' => null,
                'request_id' => $requestId,
                'reply' => $result['reply'],
                'handoff_required' => (bool) $result['handoff_required'],
                'intent' => $result['intent'],
                'confidence' => $result['confidence'],
                'used_tools' => $result['used_tools'],
                'provider' => $result['provider'] ?? 'Gemini',
                'model' => $result['model'] ?? 'gemini-2.0-flash',
                'tool_traces' => $result['tool_traces'] ?? [],
            ];

        } catch (\Throwable $e) {
            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            Log::error('Exception in NativeChatbotEngine: ' . $e->getMessage(), [
                'request_id' => $requestId,
                'trace' => $e->getTraceAsString(),
            ]);

            $this->logAiRun(
                $businessId,
                (string) $conversation->id,
                (string) $incomingMessage->id,
                $requestId,
                'failed',
                $latencyMs,
                $e->getMessage()
            );

            return [
                'success' => false,
                'error' => $e->getMessage(),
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
}
