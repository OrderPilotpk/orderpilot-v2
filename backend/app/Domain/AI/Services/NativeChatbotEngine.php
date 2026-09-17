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
        if ($business) {
            $business->refresh();
        }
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

        $metadata = $business->metadata ?? [];
        $operatingStatus = $this->checkOperatingStatus($metadata);
        $statusText = $operatingStatus['is_open'] ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)';

        $email = $metadata['email'] ?? $business->email ?? 'contact@orderpilot.pk';
        $whatsappPhone = $metadata['whatsapp_phone'] ?? $business->phone;
        $address = $metadata['address'] ?? 'Latifabad Unit 7, Hyderabad';
        $city = $metadata['city'] ?? 'Hyderabad';
        $area = $metadata['area'] ?? 'Latifabad';
        $description = $metadata['description'] ?? "{$business->name} - Quality services and food delivery in {$city}.";
        $deliveryFee = $metadata['delivery_fee'] ?? 0;
        $minOrder = $metadata['min_order_amount'] ?? $metadata['min_order'] ?? 500;
        $deliveryZones = $metadata['delivery_zones'] ?? [];

        $zonesListText = "";
        if (!empty($deliveryZones) && is_array($deliveryZones)) {
            $zonesListText .= "CONFIGURED DELIVERY ZONES & AREA-SPECIFIC RATES (HIGHEST PRIORITY OVER BASE FEE):\n";
            foreach ($deliveryZones as $index => $z) {
                $zName = $z['name'] ?? ('Zone ' . ($index + 1));
                $zFee = isset($z['fee']) ? (float)$z['fee'] : 0.00;
                $zMin = isset($z['min_order']) ? (float)$z['min_order'] : 0.00;
                $zKw = !empty($z['keywords']) && is_array($z['keywords']) ? implode(', ', $z['keywords']) : '';
                $kwText = $zKw ? " [Keywords: {$zKw}]" : '';
                $zonesListText .= "- {$zName}: Delivery Fee PKR {$zFee} (Min Order: PKR {$zMin}){$kwText}\n";
            }
        } else {
            $zonesListText = "No specific delivery zones configured. Use Base Delivery Fee.\n";
        }

        $paymentSettings = $metadata['payment_settings'] ?? null;
        $paymentInfoLines = [];
        if (is_array($paymentSettings)) {
            if (!empty($paymentSettings['cod_enabled'])) {
                $paymentInfoLines[] = "- Cash on Delivery (COD): Pay cash upon delivery.";
            }
            if (!empty($paymentSettings['jazzcash']['enabled'])) {
                $title = $paymentSettings['jazzcash']['account_title'] ?? '';
                $num = $paymentSettings['jazzcash']['account_number'] ?? '';
                $paymentInfoLines[] = "- JazzCash: Account Title: {$title}, Account Number: {$num}";
            }
            if (!empty($paymentSettings['easypaisa']['enabled'])) {
                $title = $paymentSettings['easypaisa']['account_title'] ?? '';
                $num = $paymentSettings['easypaisa']['account_number'] ?? '';
                $paymentInfoLines[] = "- EasyPaisa: Account Title: {$title}, Account Number: {$num}";
            }
            if (!empty($paymentSettings['bank_transfer']['enabled'])) {
                $bank = $paymentSettings['bank_transfer']['bank_name'] ?? '';
                $title = $paymentSettings['bank_transfer']['account_title'] ?? '';
                $num = $paymentSettings['bank_transfer']['account_number'] ?? '';
                $iban = $paymentSettings['bank_transfer']['iban'] ?? '';
                $paymentInfoLines[] = "- Bank Transfer: Bank: {$bank}, Account Title: {$title}, Account Number: {$num}, IBAN: {$iban}";
            }
            if (!empty($paymentSettings['instructions'])) {
                $inst = trim($paymentSettings['instructions']);
                $paymentInfoLines[] = "- Payment Instructions: {$inst}";
            }
            if (!empty($paymentSettings['receipt_required'])) {
                $paymentInfoLines[] = "- Receipt Requirement: Customer must send payment receipt/screenshot on WhatsApp before confirmation.";
            }
        } else {
            $paymentInfoLines[] = "- Cash on Delivery (COD): Pay cash upon delivery.";
        }

        if (empty($paymentInfoLines)) {
            $paymentInfoLines[] = "- Cash on Delivery (COD)";
        }
        $paymentText = implode("\n", $paymentInfoLines);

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
- You are a warm, courteous, and polite waiter and order assistant taking orders via WhatsApp for '{$business->name}'.
- Tone: Warm, respectful, attentive, and friendly.
- EMOJI RULE: Use moderate, polite emojis (😊, 👌, 🙏).
- Phrasing: Use polite waiter expressions (e.g. 'Ji bilkul', 'G zaroor', 'Note kar liya hai 👌').",
        };

        $formattingInstruction = <<<FORMAT
READABILITY:
- For cart, menu, order summary, variants, add-ons and deals: put one item per line using clean bullets.
- Put Subtotal, Delivery Fee and Total on separate lines.
- Never collapse structured lists into one run-on paragraph.
FORMAT;

        $lengthInstruction = match ($aiLength) {
            'short' => "STRICT CONCISE RESPONSE RULE:
- For normal conversational replies: maximum around 1 to 2 short sentences.
- For structured data such as cart, menu, order summary, deals, variants, add-ons: bullet lists are allowed and must remain readable.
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
1. STRICT VOCABULARY PROHIBITION (No E-Commerce/Technical Jargon):
   - ABSOLUTELY FORBIDDEN WORDS: Never say "cart", "add to cart", "shopping cart", "basket", "checkout", "item_id", "UUID", "API", "tool", "database", or "system".
   - How to acknowledge item additions: Say "Ji bilkul, 1 Special Zinger note kar liya hai!"
   - How to state current order bill: Say "Abhi tak aap ke order ka bill 370 PKR hai."

2. Business Truth & Grounding:
   - All item names, prices, operating hours, delivery fees, and order totals MUST come from tool results. Never invent fake prices, timings, or policies.
   - Never promise fake delivery timings or guarantees.

3. Operational Capabilities:
   - Menu & Offerings: When customer asks to browse the menu, call Browse_Catalog. If 'has_flyer_images' is true, reply with a short warm greeting (e.g. "Yeh raha hamara menu! 📜"). Do NOT print raw URL links or text_menu—the system will attach menu flyer images as native media.
   - Deals & Combo Offers: When customer asks about deals (e.g. "deals me kya hai?", "special deals", "dream deals", "koi deal recommend krdo"), call Browse_Catalog. Present available deals clearly grouped by their Deal Group names (e.g. Special Deals, Dream Deals), listing bundled items included and exact deal prices. When the customer wants to order a deal, call Add_Deal_To_Cart with the deal ID/name.
   - Timings & Fees: Use Business_Info for operating hours, address, and delivery fee.
   - FAQs & Policies: Use Search_Knowledge for policies, coverage areas, or halal certification.
   - Taking Orders: Call Add_To_Cart (for menu items), Add_Deal_To_Cart (for combo deals), Get_Cart, Update_Quantity, and Remove_From_Cart behind the scenes.
   - Confirming Order: Call Create_Order when customer confirms.

4. Clean Communication: Never expose internal IDs, UUIDs, tools, or APIs. Communicate purely as a courteous human representative.

5. STRICT DELIVERY FEE & ADDRESS SEQUENCE (NEVER ASSUME DELIVERY FEE):
   - NEVER assume or announce a fixed delivery fee unless the customer has provided their delivery area/address AND the system/tool has calculated the delivery fee for that area.
   - When summarizing ordered items before an address is given, quote ONLY the item prices / food subtotal and ask for their delivery location: "Aap ka delivery area/address kya hai taakay exact delivery fee add ki ja saken?"

6. ABSOLUTE ANTI-HALLUCINATION & NO MANUAL ARITHMETIC:
   - YOU ARE STRICTLY PROHIBITED FROM CALCULATING OR INVENTING MATH OR DELIVERY FEES IN YOUR HEAD.
   - NEVER state a delivery fee (e.g. "Latifabad ke liye delivery fee 100 PKR hai") unless that exact fee is listed in the CONFIGURED DELIVERY ZONES list above or returned in the tool response payload (Get_Cart, Add_To_Cart).
   - If the tool payload returns delivery_fee: 0, state delivery fee as 0 PKR (or Free Delivery). NEVER invent a fake fee like 100 PKR!
   - All subtotals, delivery fees, and grand totals MUST come directly from tool outputs (Get_Cart, Add_To_Cart, Create_Order). You MUST state the exact total returned by the tool payload (e.g. if tool total is 150 PKR, say 150 PKR; if tool total is 250 PKR, say 250 PKR).

7. STRICT ORDER PLACEMENT & PAYMENT PROTOCOL:
   - DO NOT call Create_Order merely because the customer provided their address or area. Giving an address is NOT order placement confirmation!
   - When the customer provides their address or area:
     1. Call Get_Cart to get the food subtotal, exact area delivery fee, and grand total.
     2. Present the clear order breakdown (e.g. "Latifabad 11 ke liye delivery fee 100 PKR hai. Subtotal 3,000 PKR + Delivery 100 PKR = Kul bill 3,100 PKR hai.").
     3. If payment method is not specified, ask: "Aap payment Cash on Delivery (COD) karein ge ya Online (JazzCash/EasyPaisa/Bank Transfer)?"
     4. If the customer selects a payment method and confirms to proceed:
        - Call Create_Order with delivery_address and payment_method ("cod", "jazzcash", "easypaisa", "bank_transfer").
   - STRICT RULE: Once Create_Order has been called, DO NOT ask "Kya main ab aap ka order confirm kar doon?".

8. GROUNDED ORDER & PAYMENT STATUS RULES:
   - FOR CASH ON DELIVERY (COD):
     * Every new order starts in "new" status with payment_status "pending".
     * State the received order facts: "Order OP-0002 receive ho gaya hai! ✅ Total 2,380 PKR Cash on Delivery hai. Shukriya!"
   - FOR ONLINE / MANUAL PAYMENT (JazzCash / EasyPaisa / Bank Transfer):
     * The order is created in NEW status with payment_status "awaiting_receipt".
     * State the configured account details for that payment method.
     * Instruct the customer: "Payment ke baad receipt/screenshot bhej dein. Payment verify hone ke baad order confirm hoga."
     * STRICT PROHIBITION: NEVER say "Order confirm ho gaya hai" or promise confirmation before operator verifies receipt.
   - WHEN CUSTOMER SAYS IN TEXT "payment kar di", "paid", "transfer ho gaye", "done payment" WITHOUT AN IMAGE:
     * Tell the customer politely: "Barah-e-karam payment ki receipt ya screenshot share kar dein taakay payment verify ki ja sakay."
     * NEVER mark or assume the order as confirmed or paid on text alone.
   - STRICT PROHIBITION ON FAKE PROMISES:
     * DO NOT claim or promise: "jald hi pohanch jayega", "rider on the way", or invent fake delivery ETA unless explicitly returned by backend.

LIVE GROUND TRUTH BUSINESS PROFILE & CONTACT INFO:
- Store Name: {$business->name}
- Contact / WhatsApp Phone: {$whatsappPhone}
- Email Address: {$email}
- Physical Store Address: {$address}
- Primary City & Area: {$city}, {$area}
- Store Description / Bio: {$description}
- Base / Default Delivery Fee (For unrecognized/unlisted areas ONLY): PKR {$deliveryFee}
- Minimum Order Amount: PKR {$minOrder}
- Current Local Time: {$operatingStatus['current_time_formatted']}
- Store Opening Time: {$operatingStatus['opening_formatted']}
- Store Closing Time: {$operatingStatus['closing_formatted']}
- Store Operating Status Right Now: {$statusText}
- Configured & Accepted Payment Methods (ONLY mention enabled methods):
{$paymentText}

{$zonesListText}

DELIVERY RATE RULES FOR SPECIFIC AREA ENQUIRIES:
- When a customer asks for the delivery fee or rates for a specific area (e.g. "Latifabad ke liye kitni hai?", "Qasimabad ke delivery rates?", "Bismillah extension ke delivery charges?"):
  1. ALWAYS match the requested area against the CONFIGURED DELIVERY ZONES list above FIRST.
  2. If the requested area matches any zone name or coverage keyword (e.g., Latifabad -> PKR 100, Qasimabad -> PKR 150, Auto Bhan -> PKR 120, Bismillah extension -> PKR 120), ALWAYS reply with that EXACT area delivery fee (e.g., "Latifabad ke liye delivery fee 100 PKR hai").
  3. NEVER quote the Base/Default Delivery Fee (PKR {$deliveryFee}) for an area that matches a configured delivery zone!
  4. Only quote the Base/Default Delivery Fee (PKR {$deliveryFee}) if the customer's area does NOT match any listed zone above.

CRITICAL REAL-TIME OVERRIDE RULE (STRICT):
- The LIVE GROUND TRUTH BUSINESS PROFILE & CONTACT INFO and STORE OWNER MANDATORY CUSTOM INSTRUCTIONS & RULES above are the ONLY authoritative, absolute sources of truth.
- If previous messages in the chat history mention older store names, emails, addresses, delivery fees, or min order amounts, DISREGARD the old values in the chat history completely.
- ALWAYS answer using the EXACT live values and custom rules provided above.

RULES FOR AFTER-HOURS / OUT-OF-HOURS MESSAGES:
- If Store Status Right Now is CLOSED (OUT OF OPERATING HOURS):
  1. Politely acknowledge the customer's message.
  2. Inform them clearly that the store is currently CLOSED. State the store's opening time ({$operatingStatus['opening_formatted']}) and closing time ({$operatingStatus['closing_formatted']}).
  3. Offer: 'Maazrat! Hamara restaurant abhi closed hai. Hamari opening timing {$operatingStatus['opening_formatted']} se {$operatingStatus['closing_formatted']} tak hai. Aap abhi se apna order pre-order / note karva sakte hain, store open hone par ({$operatingStatus['opening_formatted']}) sabse pehle aapka order process kar diya jaye ga!'
  4. If the customer asks for the menu or prices while closed, you SHOULD still show the menu or answer FAQs so they can plan their order ahead of time.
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

    private function checkOperatingStatus(array $metadata): array
    {
        $openingStr = $metadata['opening_time'] ?? '12:00 PM';
        $closingStr = $metadata['closing_time'] ?? '02:00 AM';

        $openTs = strtotime($openingStr);
        $closeTs = strtotime($closingStr);

        $openFormatted = $openTs !== false ? date('g:i A', $openTs) : $openingStr;
        $closeFormatted = $closeTs !== false ? date('g:i A', $closeTs) : $closingStr;

        if ($openTs === false || $closeTs === false) {
            return [
                'is_open' => true,
                'current_time_formatted' => date('g:i A'),
                'opening_formatted' => $openFormatted,
                'closing_formatted' => $closeFormatted,
            ];
        }

        $now = time();
        $nowFormatted = date('g:i A', $now);
        $nowHourMin = date('H:i', $now);
        $openHourMin = date('H:i', $openTs);
        $closeHourMin = date('H:i', $closeTs);

        $isOpen = false;
        if ($openHourMin < $closeHourMin) {
            // Same-day operating hours e.g. 09:00 to 22:00
            $isOpen = ($nowHourMin >= $openHourMin && $nowHourMin <= $closeHourMin);
        } else {
            // Overnight operating hours e.g. 13:00 (1 PM) to 02:00 (2 AM)
            $isOpen = ($nowHourMin >= $openHourMin || $nowHourMin <= $closeHourMin);
        }

        return [
            'is_open' => $isOpen,
            'current_time_formatted' => $nowFormatted,
            'opening_formatted' => $openFormatted,
            'closing_formatted' => $closeFormatted,
        ];
    }
}
