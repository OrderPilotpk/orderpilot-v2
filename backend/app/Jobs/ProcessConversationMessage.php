<?php

namespace App\Jobs;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessConversationMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $conversationId,
        public string $messageId
    ) {}

    public function handle(ChatbotEngine $engine): void
    {
        $lockKey = "lock:conversation:{$this->conversationId}";

        // Use atomic lock to serialize messages per conversation
        Cache::lock($lockKey, 35)->block(15, function () use ($engine) {
            $conversation = Conversation::with(['business', 'customer'])->find($this->conversationId);
            $message = Message::find($this->messageId);

            if (!$conversation || !$message) {
                Log::warning("ProcessConversationMessage aborted: Conversation or message not found", [
                    'conversation_id' => $this->conversationId,
                    'message_id' => $this->messageId,
                ]);
                return;
            }

            // 1. Check AI mode
            if ($conversation->handling_mode !== 'ai') {
                Log::info("Skipping AI: Conversation {$conversation->id} is in '{$conversation->handling_mode}' mode.");
                return;
            }

            // 2. Check Business Active & AI enabled
            if (!$conversation->business || !$conversation->business->is_active) {
                Log::info("Skipping AI: Business {$conversation->business_id} is suspended or inactive.");
                return;
            }

            if (!$conversation->business->isAiEnabled()) {
                Log::info("Skipping AI: Business {$conversation->business_id} has AI disabled.");
                return;
            }

            // 3. Prevent duplicate AI run for this message
            $existingRun = AiRun::where('conversation_id', $conversation->id)
                ->where('message_id', $message->id)
                ->where('status', 'completed')
                ->first();

            if ($existingRun) {
                Log::info("Duplicate AI run skipped for message: {$message->id}");
                return;
            }

            // 4. Deterministic /reset interceptor
            $trimmedContent = trim((string) $message->content);
            if (strcasecmp($trimmedContent, '/reset') === 0 || $trimmedContent === '/reset') {
                app(\App\Domain\Restaurant\Services\RestaurantCartService::class)->resetCart($conversation->business_id, $conversation->id);
                $conversation->update([
                    'ai_status' => 'idle',
                    'last_message_preview' => 'Current cart reset ho gaya hai.',
                    'last_message_at' => now(),
                ]);

                $replyText = "Current cart reset ho gaya hai. ✅ Naya order place karne ke liye items batayein!";
                $clientMessageId = (string) Str::uuid();
                $aiMessage = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => $clientMessageId,
                    'direction' => 'outbound',
                    'sender_type' => 'ai',
                    'content' => $replyText,
                    'status' => 'queued',
                    'metadata' => [
                        'intent' => 'reset_cart',
                        'is_deterministic' => true,
                    ],
                ]);

                event(new MessageCreated($aiMessage));
                event(new ConversationUpdated($conversation));

                if (!$conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                    if ($target) {
                        SendWhatsAppMessage::dispatch(
                            $conversation->business_id,
                            (string)$target,
                            $replyText,
                            [
                                'client_message_id' => $clientMessageId,
                                'to_jid' => (string)$target,
                            ]
                        );
                    }
                }

                return;
            }

            // 5. Deterministic Payment Method Checkout Interceptor
            $cart = \App\Models\Cart::where('business_id', $conversation->business_id)
                ->where('conversation_id', $conversation->id)
                ->where('status', 'active')
                ->with(['items', 'customer'])
                ->first();

            if ($cart && $cart->items->isNotEmpty()) {
                $deliveryAddress = $conversation->metadata['delivery_address'] 
                    ?? $cart->customer?->delivery_address 
                    ?? null;

                if (!empty($deliveryAddress)) {
                    $canonicalMethod = \App\Domain\Restaurant\Services\PaymentMethodResolver::resolve($trimmedContent);
                    if ($canonicalMethod !== null) {
                        $orderService = app(\App\Domain\Restaurant\Services\RestaurantOrderService::class);
                        $idempotencyKey = 'checkout_' . $cart->id . '_' . $canonicalMethod;

                        $orderResult = $orderService->createFromCart(
                            $conversation->business_id,
                            $conversation->id,
                            [
                                'fulfillment_type' => 'delivery',
                                'delivery_address' => $deliveryAddress,
                                'payment_method' => $canonicalMethod,
                            ],
                            $idempotencyKey
                        );

                        $orderNumber = $orderResult['order_number'] ?? '';
                        $totalAmount = number_format($orderResult['total'] ?? $cart->total, 0);
                        $business = $conversation->business;
                        $paymentService = app(\App\Services\BusinessPaymentMethodService::class);
                        $paymentResolution = $paymentService->resolve($business);
                        $methodConfig = collect($paymentResolution['methods'])->firstWhere('code', $canonicalMethod);

                        if ($canonicalMethod === 'easypaisa') {
                            $accTitle = $methodConfig['account_title'] ?? '';
                            $accNumber = $methodConfig['account_number'] ?? '';
                            $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                                . "EasyPaisa Account Details:\n"
                                . "Account Title: {$accTitle}\n"
                                . "Account Number: {$accNumber}\n\n"
                                . "Payment ke baad receipt/screenshot bhej dein.\n"
                                . "Payment verify hone ke baad order confirm hoga.";
                        } elseif ($canonicalMethod === 'jazzcash') {
                            $accTitle = $methodConfig['account_title'] ?? '';
                            $accNumber = $methodConfig['account_number'] ?? '';
                            $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                                . "JazzCash Account Details:\n"
                                . "Account Title: {$accTitle}\n"
                                . "Account Number: {$accNumber}\n\n"
                                . "Payment ke baad receipt/screenshot bhej dein.\n"
                                . "Payment verify hone ke baad order confirm hoga.";
                        } elseif ($canonicalMethod === 'bank_transfer') {
                            $bankName = $methodConfig['bank_name'] ?? '';
                            $accTitle = $methodConfig['account_title'] ?? '';
                            $accNumber = $methodConfig['account_number'] ?? '';
                            $iban = $methodConfig['iban'] ?? '';
                            $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                                . "Bank Transfer Details:\n"
                                . "Bank: {$bankName}\n"
                                . "Account Title: {$accTitle}\n"
                                . "Account Number: {$accNumber}"
                                . ($iban ? "\nIBAN: {$iban}" : "") . "\n\n"
                                . "Payment ke baad receipt/screenshot bhej dein.\n"
                                . "Payment verify hone ke baad order confirm hoga.";
                        } else { // COD
                            $replyText = "Order {$orderNumber} receive ho gaya hai! ✅\n"
                                . "Total Bill: {$totalAmount} PKR (Cash on Delivery).\n"
                                . "Hamari team jald tayyari shuru karegi. Shukriya!";
                        }

                        $clientMessageId = (string) Str::uuid();
                        $aiMessage = Message::create([
                            'business_id' => $conversation->business_id,
                            'conversation_id' => $conversation->id,
                            'client_message_id' => $clientMessageId,
                            'direction' => 'outbound',
                            'sender_type' => 'ai',
                            'content' => $replyText,
                            'status' => $conversation->isTest() ? 'sent' : 'queued',
                            'metadata' => [
                                'intent' => 'order_created',
                                'payment_method' => $canonicalMethod,
                                'order_id' => $orderResult['order_id'] ?? null,
                                'order_number' => $orderNumber,
                                'total' => (float) ($orderResult['total'] ?? $cart->total),
                                'is_deterministic' => true,
                            ],
                        ]);

                        $conversation->update([
                            'last_message_preview' => Str::limit($replyText, 120),
                            'last_message_at' => now(),
                        ]);

                        event(new MessageCreated($aiMessage));
                        event(new ConversationUpdated($conversation));

                        if (!$conversation->isTest()) {
                            $target = $conversation->canonical_reply_jid
                                ?: $conversation->remote_jid
                                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                            if ($target) {
                                SendWhatsAppMessage::dispatch(
                                    $conversation->business_id,
                                    (string)$target,
                                    $replyText,
                                    [
                                        'client_message_id' => $clientMessageId,
                                        'to_jid' => (string)$target,
                                    ]
                                );
                            }
                        }

                        return;
                    }
                }
            }

            // 6. Payment Receipt Interceptor for manual payments (P0-40)
            $isMediaMessage = ($message->message_type === 'image' 
                || $message->message_type === 'document' 
                || !empty($message->metadata['media_path']) 
                || !empty($message->metadata['image_base64'])
                || !empty($message->metadata['doc_base64']));

            if ($isMediaMessage) {
                $manualPaymentMethods = ['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank'];
                $cutoff = now()->subHours(48);

                // 1. Prefer current conversation order
                $pendingOrder = \App\Models\RestaurantOrder::where('business_id', $conversation->business_id)
                    ->where('conversation_id', $conversation->id)
                    ->whereIn('payment_method', $manualPaymentMethods)
                    ->whereIn('payment_status', ['awaiting_receipt', 'rejected', 'pending'])
                    ->where('status', '!=', 'cancelled')
                    ->where('created_at', '>=', $cutoff)
                    ->latest()
                    ->first();

                // 2. Fallback to customer's unique eligible order within bounded 48h window
                if (!$pendingOrder && !$conversation->isTest() && $conversation->customer_id) {
                    $eligibleOrders = \App\Models\RestaurantOrder::where('business_id', $conversation->business_id)
                        ->where('customer_id', $conversation->customer_id)
                        ->whereIn('payment_method', $manualPaymentMethods)
                        ->whereIn('payment_status', ['awaiting_receipt', 'rejected', 'pending'])
                        ->where('status', '!=', 'cancelled')
                        ->where('created_at', '>=', $cutoff)
                        ->latest()
                        ->get();

                    if ($eligibleOrders->count() === 1) {
                        $pendingOrder = $eligibleOrders->first();
                    } elseif ($eligibleOrders->count() > 1) {
                        $orderNumbers = $eligibleOrders->pluck('order_number')->implode(', ');
                        $replyText = "Aapke paas multiple pending orders hain ({$orderNumbers}). Barah-e-karam batayein yeh receipt kis order number ke liye hai?";
                        $clientMessageId = (string) \Illuminate\Support\Str::uuid();
                        $aiMessage = Message::create([
                            'business_id' => $conversation->business_id,
                            'conversation_id' => $conversation->id,
                            'client_message_id' => $clientMessageId,
                            'direction' => 'outbound',
                            'sender_type' => 'ai',
                            'content' => $replyText,
                            'status' => $conversation->isTest() ? 'sent' : 'queued',
                            'metadata' => [
                                'action' => 'receipt_order_disambiguation',
                                'eligible_order_numbers' => $eligibleOrders->pluck('order_number')->all(),
                                'is_deterministic' => true,
                            ],
                        ]);

                        event(new \App\Events\MessageCreated($aiMessage));
                        event(new \App\Events\ConversationUpdated($conversation));

                        if (!$conversation->isTest()) {
                            $target = $conversation->canonical_reply_jid
                                ?: $conversation->remote_jid
                                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                            if ($target) {
                                \App\Jobs\SendWhatsAppMessage::dispatch(
                                    $conversation->business_id,
                                    (string)$target,
                                    $replyText,
                                    [
                                        'client_message_id' => $clientMessageId,
                                        'to_jid' => (string)$target,
                                    ]
                                );
                            }
                        }

                        return;
                    }
                }

                if ($pendingOrder) {
                    $receiptPath = $message->metadata['media_path'] ?? null;
                    if (!$receiptPath && !empty($message->metadata['image_base64'])) {
                        $imageBytes = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $message->metadata['image_base64']));
                        $receiptDir = storage_path('app/public/payment_receipts');
                        if (!file_exists($receiptDir)) {
                            mkdir($receiptDir, 0755, true);
                        }
                        $fileName = "receipt_{$conversation->business_id}_{$message->id}.jpg";
                        file_put_contents("{$receiptDir}/{$fileName}", $imageBytes);
                        $receiptPath = "payment_receipts/{$fileName}";
                    } elseif ($receiptPath) {
                        $receiptPath = ltrim(str_replace([storage_path('app/public'), '/storage/'], '', $receiptPath), '/\\');
                    }

                    $pendingOrder->update([
                        'payment_receipt_path' => $receiptPath,
                        'payment_status' => 'verification_pending',
                    ]);

                    $conversation->update([
                        'ai_status' => 'awaiting_payment_verification',
                        'last_message_preview' => 'Receipt receive ho gayi hai. Payment verification pending hai.',
                        'last_message_at' => now(),
                    ]);

                    $replyText = "Receipt receive ho gayi hai. Payment verification pending hai.";
                    $clientMessageId = (string) Str::uuid();
                    $aiMessage = Message::create([
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'client_message_id' => $clientMessageId,
                        'direction' => 'outbound',
                        'sender_type' => 'ai',
                        'content' => $replyText,
                        'status' => $conversation->isTest() ? 'sent' : 'queued',
                        'metadata' => [
                            'intent' => 'payment_verification_required',
                            'notification_title' => 'Payment Verification Required',
                            'order_id' => $pendingOrder->id,
                            'order_number' => $pendingOrder->order_number,
                            'customer' => $conversation->customer?->name ?? 'Customer',
                            'total' => (float) $pendingOrder->total,
                            'receipt_available' => true,
                            'is_deterministic' => true,
                        ],
                    ]);

                    event(new MessageCreated($aiMessage));
                    event(new ConversationUpdated($conversation));

                    if (!$conversation->isTest()) {
                        $target = $conversation->canonical_reply_jid
                            ?: $conversation->remote_jid
                            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                        if ($target) {
                            SendWhatsAppMessage::dispatch(
                                $conversation->business_id,
                                (string)$target,
                                $replyText,
                                [
                                    'client_message_id' => $clientMessageId,
                                    'to_jid' => (string)$target,
                                ]
                            );
                        }
                    }

                    return;
                } else {
                    // Safe response when no eligible pending order exists (Requirement 6: No false claim)
                    $replyText = "Image receive ho gayi hai, lekin is waqt aap ka koi pending order record nahi hai. Naya order place karne ke liye items batayein.";
                    $clientMessageId = (string) Str::uuid();
                    $aiMessage = Message::create([
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'client_message_id' => $clientMessageId,
                        'direction' => 'outbound',
                        'sender_type' => 'ai',
                        'content' => $replyText,
                        'status' => $conversation->isTest() ? 'sent' : 'queued',
                        'metadata' => [
                            'intent' => 'no_pending_order_for_receipt',
                            'is_deterministic' => true,
                        ],
                    ]);

                    $conversation->update([
                        'last_message_preview' => Str::limit($replyText, 120),
                        'last_message_at' => now(),
                    ]);

                    event(new MessageCreated($aiMessage));
                    event(new ConversationUpdated($conversation));

                    if (!$conversation->isTest()) {
                        $target = $conversation->canonical_reply_jid
                            ?: $conversation->remote_jid
                            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                        if ($target) {
                            SendWhatsAppMessage::dispatch(
                                $conversation->business_id,
                                (string)$target,
                                $replyText,
                                [
                                    'client_message_id' => $clientMessageId,
                                    'to_jid' => (string)$target,
                                ]
                            );
                        }
                    }

                    return;
                }
            }

            // 6. Call Chatbot Engine (Native Gemini)
            $result = $engine->respond($conversation, $message);

            if (empty($result['success'])) {
                $errorMsg = \App\Services\SensitiveDataRedactor::redact((string) ($result['error'] ?? 'unknown_error'));
                $isQuotaError = str_contains(strtolower($errorMsg), '429') ||
                                str_contains(strtolower($errorMsg), 'quota') ||
                                str_contains(strtolower($errorMsg), 'resource_exhausted') ||
                                str_contains(strtolower($errorMsg), 'rate limit');

                if ($isQuotaError) {
                    Log::critical("CRITICAL: GEMINI API QUOTA EXCEEDED [Business ID: {$conversation->business_id}] [Conversation ID: {$conversation->id}]: {$errorMsg}");
                } else {
                    Log::error("AI response failed for conversation {$conversation->id}: {$errorMsg}");
                }

                $conversation->update(['ai_status' => 'needs_attention']);
                
                // Create System Alert Message in Inbox for Business Owner
                $alertText = "⚠️ SYSTEM ALERT: AI error encountered (" . Str::limit($errorMsg, 100) . "). Action required by store owner!";
                $systemAlertMsg = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => (string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'system',
                    'content' => $alertText,
                    'status' => 'sent',
                    'metadata' => [
                        'sender_name' => 'System Alert',
                        'is_system_alert' => true,
                        'error_type' => $isQuotaError ? 'quota_exceeded' : 'ai_failure',
                        'raw_error' => $errorMsg,
                    ],
                ]);
                event(new MessageCreated($systemAlertMsg));
                event(new ConversationUpdated($conversation));

                // Dispatch honest, neutral fallback notification to WhatsApp (No false staff takeover claims)
                $fallbackReply = $isQuotaError
                    ? "⚠️ Maazrat, system par temporary load hai. Barah-e-karam thori der baad dobara try karein. 🙏"
                    : "Maazrat, thora technical issue aaya hai. Barah-e-karam dobara try karein. 🙏";

                $fallbackClientMsgId = (string) Str::uuid();
                $fallbackMessage = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => $fallbackClientMsgId,
                    'direction' => 'outbound',
                    'sender_type' => 'ai',
                    'content' => $fallbackReply,
                    'status' => 'queued',
                    'metadata' => [
                        'error_type' => $isQuotaError ? 'quota_exceeded' : 'ai_failure',
                        'raw_error' => $errorMsg,
                    ],
                ]);

                $conversation->update([
                    'last_message_preview' => Str::limit($fallbackReply, 120),
                    'last_message_at' => now(),
                ]);

                event(new MessageCreated($fallbackMessage));

                if (!$conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                    if ($target) {
                        SendWhatsAppMessage::dispatch(
                            $conversation->business_id,
                            (string)$target,
                            $fallbackReply,
                            [
                                'client_message_id' => $fallbackClientMsgId,
                                'to_jid' => (string)$target,
                            ]
                        );
                    }
                }

                return;
            }

            // 5. Handle Human Takeover / Attention
            if (!empty($result['handoff_required'])) {
                $conversation->update(['ai_status' => 'needs_attention']);
                $systemAlertMsg = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => (string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'system',
                    'content' => "⚠️ SYSTEM ALERT: AI requested human takeover for this chat.",
                    'status' => 'sent',
                    'metadata' => [
                        'sender_name' => 'System Alert',
                        'is_system_alert' => true,
                    ],
                ]);
                event(new MessageCreated($systemAlertMsg));
                event(new ConversationUpdated($conversation));
            }

            // 6. Inspect tool traces for menu flyer media
            $flyerImages = [];
            if (!empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    if (($trace['tool'] ?? '') === 'Browse_Catalog') {
                        $resData = $trace['result'] ?? [];
                        if (!empty($resData['has_flyer_images']) && !empty($resData['flyer_images'])) {
                            $flyerImages = $resData['flyer_images'];
                        }
                    }
                }
            }

            // Suppress duplicate flyer images if flyer was already sent in this conversation
            // and customer is not explicitly requesting the menu flyer (e.g. "menu share krdo", "menu dikhao")
            if (!empty($flyerImages)) {
                $isAudioMessage = $message->message_type === 'audio' || str_starts_with((string) $message->content, '🎤');
                $isExplicitMenuRequest = $isAudioMessage || (bool) preg_match('/(menu|flyer|card|catalog|catalogue|rate list|price list|bhejo|share)/i', (string) $message->content);
                $alreadySentFlyer = Message::where('conversation_id', $conversation->id)
                    ->where('direction', 'outbound')
                    ->where('message_type', 'image')
                    ->exists();

                if ($alreadySentFlyer && !$isExplicitMenuRequest) {
                    Log::info("Suppressing duplicate menu flyer re-sending for conversation {$conversation->id} on item query.");
                    $flyerImages = [];
                }
            }

            // Clean reply text if flyer images are present to strip raw URLs
            $replyText = (string) ($result['reply'] ?? '');
            if (!empty($flyerImages)) {
                $replyText = preg_replace('/https?:\/\/[^\s]+/', '', $replyText);
                $replyText = trim(preg_replace('/\n\s*\n/', "\n", $replyText));
            }
            if (trim($replyText) === '') {
                $replyText = !empty($flyerImages) ? "Yeh raha hamara menu! 📜" : "Ji bilkul! Aap ki khidmat mein hazir hain.";
            }

            // Re-check handling_mode before persisting and dispatching AI reply (AI Race Safety)
            $freshConversation = Conversation::find($conversation->id);
            if (!$freshConversation || $freshConversation->handling_mode !== 'ai') {
                Log::info("ProcessConversationMessage: Outgoing AI response suppressed because conversation {$conversation->id} switched to '{$freshConversation?->handling_mode}' during processing.");
                return;
            }

            // Save Outbound AI Text Message
            $clientMessageId = (string) Str::uuid();
            $aiMessage = Message::create([
                'business_id' => $conversation->business_id,
                'conversation_id' => $conversation->id,
                'client_message_id' => $clientMessageId,
                'direction' => 'outbound',
                'sender_type' => 'ai',
                'content' => $replyText,
                'status' => $conversation->isTest() ? 'sent' : 'queued',
                'metadata' => [
                    'request_id' => $result['request_id'] ?? null,
                    'intent' => $result['intent'] ?? null,
                    'confidence' => $result['confidence'] ?? null,
                    'used_tools' => $result['used_tools'] ?? [],
                ],
            ]);

            // 7. Update Conversation Preview
            $conversation->update([
                'last_message_preview' => Str::limit($replyText, 120),
                'last_message_at' => now(),
            ]);

            // 8. Realtime Broadcasts for text message
            event(new MessageCreated($aiMessage));
            event(new ConversationUpdated($conversation));

            // 9. Create flyer image messages in Inbox for BOTH test and WhatsApp conversations
            foreach ($flyerImages as $flyer) {
                $mediaUrl = $flyer['url'] ?? null;
                if (!$mediaUrl) continue;

                $mediaClientMsgId = (string) Str::uuid();
                $mediaMsg = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => $mediaClientMsgId,
                    'direction' => 'outbound',
                    'sender_type' => 'ai',
                    'message_type' => 'image',
                    'content' => $mediaUrl,
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'media_url' => $mediaUrl,
                        'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                    ],
                ]);

                event(new MessageCreated($mediaMsg));

                // External SendWhatsAppMessage dispatch ONLY if NOT a test conversation
                if (!$conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                    if ($target) {
                        SendWhatsAppMessage::dispatch(
                            $conversation->business_id,
                            (string)$target,
                            '',
                            [
                                'client_message_id' => $mediaClientMsgId,
                                'to_jid' => (string)$target,
                                'media_url' => $mediaUrl,
                                'media_type' => $flyer['mime_type'] ?? 'image/jpeg',
                            ]
                        );
                    }
                }
            }

            // 10. Dispatch WhatsApp Outbound Text Delivery (Only if NOT a test conversation)
            if (!$conversation->isTest()) {
                $target = $conversation->canonical_reply_jid
                    ?: $conversation->remote_jid
                    ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                    ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone) . '@s.whatsapp.net') : null);

                if ($target) {
                    SendWhatsAppMessage::dispatch(
                        $conversation->business_id,
                        (string)$target,
                        $replyText,
                        [
                            'client_message_id' => $clientMessageId,
                            'to_jid' => (string)$target,
                        ]
                    );
                }
            }
        });
    }
}
