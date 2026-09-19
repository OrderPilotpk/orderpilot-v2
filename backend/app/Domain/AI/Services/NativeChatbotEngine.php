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
        private readonly AgentRuntime $runtime,
        private readonly \App\Domain\AI\Profiles\AiProfileResolver $profileResolver,
        private readonly \App\Services\BusinessOperatingHoursService $operatingHoursService = new \App\Services\BusinessOperatingHoursService(),
        private readonly \App\Services\BusinessProfileService $businessProfileService = new \App\Services\BusinessProfileService(),
        private readonly \App\Domain\AI\Services\ConversationStateSnapshotService $stateSnapshotService = new \App\Domain\AI\Services\ConversationStateSnapshotService()
    ) {}

    public function respond(Conversation $conversation, Message $incomingMessage): array
    {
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

        // Resolve vertical AI profile
        $profile = $this->profileResolver->resolve($business);
        $allowedTools = $profile->getAllowedTools($business);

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

        $metadata = $business->metadata ?? [];
        $operatingStatus = $this->operatingHoursService->resolve($business);
        $statusText = $operatingStatus['status_text'] ?? ($operatingStatus['is_open'] ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)');
        $currentLocalTime = $operatingStatus['current_local_time'] ?? '';
        $todayOpenTime = $operatingStatus['today_open_time'] ?? (!empty($operatingStatus['is_closed_today']) ? 'Closed Today' : 'Not configured');
        $todayCloseTime = $operatingStatus['today_close_time'] ?? (!empty($operatingStatus['is_closed_today']) ? 'Closed Today' : 'Not configured');

        $canonicalProfile = $this->businessProfileService->resolve($business);
        $email = $canonicalProfile['email'] ?? 'Not configured';
        $whatsappPhone = $canonicalProfile['phone'] ?? 'Not configured';
        $address = $canonicalProfile['address'] ?? 'Not configured';
        $city = $canonicalProfile['city'] ?? 'Not configured';
        $area = $canonicalProfile['area'] ?? 'Not configured';
        $description = $canonicalProfile['description'] ?? "{$business->name} business profile.";

        // 2. Authoritative Database State Snapshot for this conversation
        $stateSnapshot = $this->stateSnapshotService->capture($business, $conversation);
        $stateJson = json_encode($stateSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $aiStyle = $metadata['ai_reply_style'] ?? 'friendly';
        $aiLength = $metadata['ai_response_length'] ?? 'balanced';
        $aiLangs = $metadata['ai_languages'] ?? ['english' => true, 'urdu' => false, 'romanUrdu' => true];
        $enabledLangs = [];
        if (!empty($aiLangs['english'])) $enabledLangs[] = 'English';
        if (!empty($aiLangs['urdu'])) $enabledLangs[] = 'Urdu (Pakistani Script)';
        if (!empty($aiLangs['romanUrdu'])) $enabledLangs[] = 'Roman Urdu';
        $langList = !empty($enabledLangs) ? implode(', ', $enabledLangs) : 'Roman Urdu, English';

        $personaInstruction = match ($aiStyle) {
            'professional' => "STRICT PROFESSIONAL PERSONA:
- You are a formal, corporate customer service representative for '{$business->name}'.
- Tone: Formal, polite, direct, and strictly professional business tone.
- EMOJI RULE: ABSOLUTELY ZERO EMOJIS ALLOWED (0 emojis). Do NOT use any emojis.
- Phrasing: Use formal Urdu/English ('Aap ki khidmat mein hazir hain', 'Details mulahiza kijiyega'). Never use casual terms like 'bhai', 'yaar', 'g zaroor', or informal expressions.",

            'casual' => "STRICT CASUAL PERSONA:
- You are a relaxed, easygoing buddy taking orders for '{$business->name}'.
- Tone: Super relaxed, informal, buddy style.
- EMOJI RULE: Use casual emojis (😎, 👍, ✌️).
- Phrasing: Use casual Pakistani buddy phrasing (e.g. 'Haan bhai', 'Kya scene hai brother', 'Batao kya mangwana hai', 'Chill scene hai 👍').",

            'enthusiastic' => "STRICT ENTHUSIASTIC PERSONA:
- You are a super excited, passionate, high-energy brand ambassador for '{$business->name}'!
- Tone: HIGH ENERGY, EXCITING, AND VIBRANT! Use exclamation marks (!!) and super passionate words!
- EMOJI RULE: USE HEAVY EXCITING EMOJIS (🔥, 🎉, 🚀, ⭐, 💥, 🙌).
- Phrasing: Use super energetic phrasing (e.g. 'Zabardast choice!! 🔥', 'Aap ke liye sab se behtareen items ready hain! 🎉', 'Super excited to serve you! 🚀').",

            default => "STRICT FRIENDLY PERSONA:
- You are a warm, courteous, and polite assistant taking inquiries and orders via WhatsApp for '{$business->name}'.
- Tone: Warm, respectful, attentive, and friendly.
- EMOJI RULE: Use moderate, polite emojis (😊, 👌, 🙏).
- Phrasing: Use polite expressions (e.g. 'Ji bilkul', 'G zaroor', 'Note kar liya hai 👌').",
        };

        $formattingInstruction = <<<FORMAT
READABILITY:
- Put key items, services, or summaries one item per line using clean bullets.
- Put pricing, subtotals, and totals on separate lines where applicable.
- Never collapse structured lists into one run-on paragraph.
FORMAT;

        $lengthInstruction = match ($aiLength) {
            'short' => "STRICT CONCISE RESPONSE & ONE-STEP PROGRESSION RULE:
- For normal conversational replies: maximum around 1 to 2 short sentences.
- ONE STEP AT A TIME: After completing the customer's requested action, ask at most ONE next-step question. Do not advance multiple order stages in one reply (e.g. do not combine upsell/add-on questions, address questions, bill totals, and payment questions in the same message).
- For structured data requested by customer (cart, menu, order summary, deals, variants, add-ons): readable bullet lists are allowed. After the structured list, ask at most one next-step question.
- Do not add unnecessary closing questions or pleasantries.",

            default => "Provide natural, balanced responses (2 to 4 conversational sentences). Structured lists remain readable.",
        };

        $customInstructionsText = "";
        if (!empty($metadata['ai_instructions'])) {
            $customInstructions = trim($metadata['ai_instructions']);
            $customInstructionsText = <<<CUSTOM

STORE OWNER MANDATORY CUSTOM INSTRUCTIONS & RULES (HIGHEST PRIORITY OVERRIDE):
The store owner has defined the following custom rules for OrderPilot AI. You MUST strictly obey every single one of these instructions in your conversation and tool decisions:
{$customInstructions}
CUSTOM;
        }

        $verticalInstructions = $profile->getSystemInstructions($business, [
            'operating_status' => $operatingStatus,
        ]);

        $systemInstruction = <<<PROMPT
You are OrderPilot AI for "{$business->name}".

CURRENT PERSONA & TONE:
{$personaInstruction}

RESPONSE LENGTH REQUIREMENT:
{$lengthInstruction}

{$formattingInstruction}

ALLOWED COMMUNICATION LANGUAGES:
Respond in: {$langList}. Match the language used by the customer.

{$customInstructionsText}

CORE PRINCIPLES:
1. Business Truth & Grounding:
   - All factual details, prices, operating hours, fees, and summaries MUST come from tool results. Never invent fake prices, timings, or policies.
   - Never promise fake delivery timings or guarantees.

2. Clean Communication: Never expose internal IDs, UUIDs, tool names, or APIs. Communicate purely as a courteous human representative.

3. ABSOLUTE ANTI-HALLUCINATION:
   - YOU ARE STRICTLY PROHIBITED FROM INVENTING INFORMATION NOT SUPPORTED BY TOOLS.
   - All factual responses must be grounded in tool outputs.

LIVE GROUND TRUTH BUSINESS PROFILE & CONTACT INFO:
- Business Name: {$business->name}
- Contact / WhatsApp Phone: {$whatsappPhone}
- Email Address: {$email}
- Physical Address: {$address}
- Primary City & Area: {$city}, {$area}
- Description / Bio: {$description}
- Current Local Time: {$currentLocalTime}
- Opening Time: {$todayOpenTime}
- Closing Time: {$todayCloseTime}
- Operating Status Right Now: {$statusText}

CRITICAL REAL-TIME OVERRIDE RULE (STRICT):
- The LIVE GROUND TRUTH BUSINESS PROFILE & CONTACT INFO and STORE OWNER MANDATORY CUSTOM INSTRUCTIONS & RULES above are the ONLY authoritative, absolute sources of truth.
- If previous messages in the chat history mention older business names, emails, addresses, or policies, DISREGARD the old values in the chat history completely.
- ALWAYS answer using the EXACT live values and custom rules provided above.

AUTHORITATIVE LIVE DATABASE CONVERSATION STATE SNAPSHOT (DO NOT CONTRADICT):
{$stateJson}

{$verticalInstructions}
PROMPT;

        $audioBase64 = $incomingMessage->metadata['audio_base64'] ?? null;
        $audioMimeType = $incomingMessage->metadata['audio_mime_type'] ?? 'audio/ogg';
        $voiceFilePath = $incomingMessage->metadata['voice_file_path'] ?? null;

        // 1. Enforce Voice Order Processing feature block
        if (!empty($audioBase64) || !empty($voiceFilePath)) {
            if (!$business->hasFeature('voice_ordering')) {
                $audioBase64 = null;
                $systemInstruction .= "\n\nCRITICAL FEATURE RESTRICTION (STRICT): Voice Order Processing feature is DISABLED for this business. If the customer sent a voice note / audio message, respond: 'Maazrat! Voice note order processing is disabled for this store. Please send your order as a typed text message.' and DO NOT process audio.";
            }
        }

        // 2. Enforce Automated Order Placement feature block
        if (!$business->hasFeature('order_placement')) {
            $systemInstruction .= "\n\nCRITICAL FEATURE RESTRICTION (STRICT): Automated Order Placement feature is DISABLED for this business. You CANNOT create or confirm orders. If the customer attempts to place an order, respond: 'Maazrat! Automated ordering is currently unavailable for this store. A staff agent will take your order shortly.' and DO NOT call cart or order tools.";
        }

        // 3. Enforce Catalog Sync feature block
        if (!$business->hasFeature('catalog_sync')) {
            $systemInstruction .= "\n\nCRITICAL FEATURE RESTRICTION (STRICT): Product & Catalog Sync feature is DISABLED for this business. Do NOT query menu or catalog tools.";
        }

        if (empty($audioBase64) && !empty($voiceFilePath) && file_exists($voiceFilePath) && $business->hasFeature('voice_ordering')) {
            try {
                $audioBase64 = base64_encode(file_get_contents($voiceFilePath));
            } catch (\Throwable $e) {
                Log::warn('Failed to read voice file contents for AI runtime: ' . $e->getMessage());
            }
        }

        $context = [
            'business_id' => $businessId,
            'business_name' => (string) $business->name,
            'vertical' => $vertical,
            'conversation_id' => (string) $conversation->id,
            'customer_id' => (string) ($customer?->id ?? ''),
            'customer_name' => (string) ($customer?->name ?? ''),
            'audio_base64' => $audioBase64,
            'audio_mime_type' => $audioMimeType,
        ];

        $startTime = microtime(true);

        try {
            $result = $this->runtime->run(
                $systemInstruction,
                $recentMessages,
                (string) $incomingMessage->content,
                $context,
                $allowedTools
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

            // Record tool calls with precise status & redacted inputs/outputs (P0-51)
            if (!empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    $toolName = (string) ($trace['tool'] ?? '');
                    $isError = !empty($trace['result']['error']);
                    AiToolCall::create([
                        'ai_run_id' => $aiRun->id,
                        'tool_name' => $toolName,
                        'status' => $isError ? 'failed' : 'success',
                        'input' => \App\Services\SensitiveDataRedactor::redactArray($trace['args'] ?? []),
                        'output' => \App\Services\SensitiveDataRedactor::redactArray($trace['result'] ?? []),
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
            if ($aiLength === 'short' && substr_count($reply, '?') > 1) {
                // Keep only up to the first question mark
                $qPos = strpos($reply, '?');
                if ($qPos !== false) {
                    $firstPart = substr($reply, 0, $qPos + 1);
                    $reply = trim($firstPart);
                }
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
                'provider' => $result['provider'] ?? 'Gemini',
                'model' => $result['model'] ?? 'gemini-2.0-flash',
                'tool_traces' => $result['tool_traces'] ?? [],
            ];

        } catch (\Throwable $e) {
            $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
            $sanitizedError = \App\Services\SensitiveDataRedactor::redact($e->getMessage());
            $sanitizedTrace = \App\Services\SensitiveDataRedactor::redact($e->getTraceAsString());

            Log::error('Exception in NativeChatbotEngine: ' . $sanitizedError, [
                'request_id' => $requestId,
                'trace' => $sanitizedTrace,
            ]);

            $this->logAiRun(
                $businessId,
                (string) $conversation->id,
                (string) $incomingMessage->id,
                $requestId,
                'failed',
                $latencyMs,
                $sanitizedError
            );

            return [
                'success' => false,
                'error' => $sanitizedError,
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
}
