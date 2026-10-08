<?php

namespace App\Jobs;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Runtime\BusinessApiRuntimeNotEnabledException;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AiRun;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\BusinessPaymentMethodService;
use App\Services\PaymentReceiptStorageService;
use App\Services\SensitiveDataRedactor;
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

        // Use atomic lock to serialize messages per conversation (extended TTL prevents lock expiration during AI execution)
        Cache::lock($lockKey, 120)->block(30, function () use ($engine) {
            $conversation = Conversation::with(['business', 'customer'])->find($this->conversationId);
            $message = Message::find($this->messageId);

            if (! $conversation || ! $message) {
                Log::warning('ProcessConversationMessage aborted: Conversation or message not found', [
                    'conversation_id' => $this->conversationId,
                    'message_id' => $this->messageId,
                ]);

                return;
            }

            // 1. Check AI mode & Blocked state
            if ($conversation->isBlocked() || $conversation->blocked_at !== null) {
                Log::info("Skipping AI: Conversation {$conversation->id} is blocked.");

                return;
            }

            if ($conversation->handling_mode !== 'ai') {
                Log::info("Skipping AI: Conversation {$conversation->id} is in '{$conversation->handling_mode}' mode.");

                return;
            }

            // 2. Check Business Active & AI enabled
            if (! $conversation->business || ! $conversation->business->is_active) {
                Log::info("Skipping AI: Business {$conversation->business_id} is suspended or inactive.");

                return;
            }

            if (! $conversation->business->isAiEnabled()) {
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

            // 4. Deterministic reset interceptor (/reset, /clear, reset, clear, start over, new order, etc.)
            $sessionManager = app(ConversationSessionManager::class);
            if ($sessionManager->isResetCommand($message->content)) {
                $resetResult = $sessionManager->handleResetCommand($conversation, $message);
                $replyText = $resetResult['reply'];
                $conversation->update([
                    'ai_status' => 'idle',
                    'last_message_preview' => $replyText,
                    'last_message_at' => now(),
                ]);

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

                if (! $conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                    if ($target) {
                        SendWhatsAppMessage::dispatch(
                            $conversation->business_id,
                            (string) $target,
                            $replyText,
                            [
                                'client_message_id' => $clientMessageId,
                                'to_jid' => (string) $target,
                            ]
                        );
                    }
                }

                return;
            }

            // 5. Deterministic Payment Method Checkout Interceptor
            $trimmedContent = trim((string) $message->content);
            $pendingClarification = $conversation->metadata['pending_clarification'] ?? null;
            $isAwaitingPaymentMethod = is_array($pendingClarification)
                && ($pendingClarification['type'] ?? null) === 'payment_selection';

            $cart = Cart::where('business_id', $conversation->business_id)
                ->where('conversation_id', $conversation->id)
                ->where('status', 'active')
                ->with(['items', 'customer'])
                ->first();

            if (preg_match('/(?:^|\b)(?:cart|basket)\s*(?:dikha|bata|show|check|dekhna|dikhayein)|(?:total|bill)\s*(?:dikha|bata|show|check)/iu', $trimmedContent)) {
                $cartTool = app(GetCartTool::class);
                $cartResult = $cartTool->execute([], [
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                ]);
                $itemsText = collect($cartResult['items'] ?? [])->map(function ($item) {
                    return ($item['quantity'] ?? 0).'x '.($item['name'] ?? 'Item').' — Rs '.number_format((float) ($item['line_total'] ?? 0), 0);
                })->implode("\n");
                $replyText = ! empty($cartResult['is_empty'])
                    ? 'Aap ki cart abhi khali hai.'
                    : "Aap ki cart:\n{$itemsText}\n\nSubtotal: Rs ".number_format((float) ($cartResult['subtotal'] ?? 0), 0)."\nTotal: Rs ".number_format((float) ($cartResult['total'] ?? 0), 0).'.';

                if ($this->isStaleTurn($conversation, $message)) {
                    Log::info("ProcessConversationMessage: Suppressing stale deterministic cart read reply for conversation {$conversation->id}.");

                    return;
                }

                $this->sendDeterministicReply($conversation, $replyText, [
                    'intent' => 'cart_read',
                    'is_deterministic' => true,
                    'cart_version' => $cartResult['version'] ?? 0,
                    'total' => (float) ($cartResult['total'] ?? 0),
                ]);

                return;
            }

            $grounder = app(CustomerChoiceGrounder::class);
            $pendingVariant = $grounder->getPendingClarification($conversation);
            if (($pendingVariant['type'] ?? null) === 'variant_selection' && ! empty($pendingVariant['menu_item_id'])) {
                $pendingItem = MenuItem::where('business_id', $conversation->business_id)
                    ->whereKey($pendingVariant['menu_item_id'])
                    ->with('variants')
                    ->first();
                $resolvedVariant = $pendingItem
                    ? $grounder->resolveGroundedVariant($pendingItem, $trimmedContent, $conversation)
                    : null;

                if ($resolvedVariant) {
                    $mutation = app(AddToCartTool::class)->execute([
                        'item_id' => (string) $pendingItem->id,
                        'quantity' => (int) ($pendingVariant['quantity'] ?? 1),
                        'variant_id' => (string) $resolvedVariant['variant']->id,
                    ], [
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'incoming_text' => $message->content,
                    ]);

                    if (! empty($mutation['success'])) {
                        $autoAddedNames = [];
                        $receiptMutation = $mutation;
                        $plan = $conversation->fresh()->metadata['pending_order_plan'] ?? null;
                        if (is_array($plan) && ! empty($plan['intents'])) {
                            foreach ($plan['intents'] as $intent) {
                                if (($intent['state'] ?? '') !== 'pending' || ! empty($intent['requires_variant'])) {
                                    continue;
                                }

                                $siblingMutation = app(AddToCartTool::class)->execute([
                                    'item_id' => (string) ($intent['menu_item_id'] ?? ''),
                                    'quantity' => max(1, (int) ($intent['quantity'] ?? 1)),
                                ], [
                                    'business_id' => $conversation->business_id,
                                    'conversation_id' => $conversation->id,
                                    'incoming_text' => $message->content,
                                ]);

                                if (! empty($siblingMutation['success'])) {
                                    $autoAddedNames[] = (string) ($intent['item_name'] ?? 'Item');
                                    $receiptMutation = $siblingMutation;
                                }
                            }
                        }

                        $itemName = $mutation['added_item']['name'] ?? $pendingItem->name;
                        $variantName = $mutation['added_item']['variant'] ?? $resolvedVariant['variant']->name;
                        $siblingText = $autoAddedNames !== [] ? ' '.implode(', ', $autoAddedNames).' bhi note kar liya hai.' : '';
                        $replyText = "{$itemName} ({$variantName}) cart mein add kar diya hai.{$siblingText} Total: Rs ".number_format((float) ($receiptMutation['total'] ?? 0), 0).'.';
                        $this->sendDeterministicReply($conversation, $replyText, [
                            'intent' => 'variant_clarification_resolved',
                            'is_deterministic' => true,
                            'receipt' => [
                                'action' => 'add_to_cart',
                                'item_id' => $mutation['added_item']['menu_item_id'] ?? $pendingItem->id,
                                'variant_id' => $resolvedVariant['variant']->id,
                                'cart_version' => $receiptMutation['version'] ?? null,
                                'total' => (float) ($receiptMutation['total'] ?? 0),
                            ],
                        ]);

                        return;
                    }
                }
            }

            if ($isAwaitingPaymentMethod && $cart && $cart->items->isNotEmpty()) {
                $deliveryAddress = $conversation->metadata['delivery_address']
                    ?? $cart->customer?->delivery_address
                    ?? null;

                if (! empty($deliveryAddress)) {
                    $canonicalMethod = PaymentMethodResolver::resolve($trimmedContent);
                    $paymentService = app(BusinessPaymentMethodService::class);
                    $paymentResolution = $paymentService->resolve($conversation->business);
                    $methodConfig = $canonicalMethod === null
                        ? null
                        : collect($paymentResolution['methods'])->firstWhere('code', $canonicalMethod);

                    if ($methodConfig === null) {
                        $availableMethods = collect($paymentResolution['methods'])
                            ->pluck('name')
                            ->filter()
                            ->values()
                            ->implode(', ');
                        $replyText = $availableMethods !== ''
                            ? "Barah-e-karam available payment method select karein: {$availableMethods}."
                            : 'Is waqt koi payment method configured nahi hai. Barah-e-karam restaurant staff se rabta karein.';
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
                                'intent' => 'payment_method_selection_required',
                                'is_deterministic' => true,
                            ],
                        ]);

                        $conversation->update([
                            'last_message_preview' => Str::limit($replyText, 120),
                            'last_message_at' => now(),
                        ]);

                        event(new MessageCreated($aiMessage));
                        event(new ConversationUpdated($conversation));

                        if (! $conversation->isTest()) {
                            $target = $conversation->canonical_reply_jid
                                ?: $conversation->remote_jid
                                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                            if ($target) {
                                SendWhatsAppMessage::dispatch(
                                    $conversation->business_id,
                                    (string) $target,
                                    $replyText,
                                    [
                                        'client_message_id' => $clientMessageId,
                                        'to_jid' => (string) $target,
                                    ]
                                );
                            }
                        }

                        return;
                    }

                    if ($canonicalMethod !== null) {
                        $orderService = app(RestaurantOrderService::class);
                        $idempotencyKey = 'checkout_'.$cart->id.'_'.$canonicalMethod;

                        try {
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
                        } catch (CommercialOrderRestrictedException $e) {
                            $this->sendDeterministicReply(
                                $conversation,
                                'New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly.',
                                [
                                    'intent' => 'ordering_temporarily_unavailable',
                                    'is_deterministic' => true,
                                ]
                            );

                            return;
                        }

                        $orderNumber = $orderResult['order_number'] ?? '';
                        $totalAmount = number_format($orderResult['total'] ?? $cart->total, 0);
                        $business = $conversation->business;
                        if ($canonicalMethod === 'easypaisa') {
                            $accTitle = $methodConfig['account_title'] ?? '';
                            $accNumber = $methodConfig['account_number'] ?? '';
                            $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                                ."EasyPaisa Account Details:\n"
                                ."Account Title: {$accTitle}\n"
                                ."Account Number: {$accNumber}\n\n"
                                ."Payment ke baad receipt/screenshot bhej dein.\n"
                                .'Payment verify hone ke baad order confirm hoga.';
                        } elseif ($canonicalMethod === 'jazzcash') {
                            $accTitle = $methodConfig['account_title'] ?? '';
                            $accNumber = $methodConfig['account_number'] ?? '';
                            $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                                ."JazzCash Account Details:\n"
                                ."Account Title: {$accTitle}\n"
                                ."Account Number: {$accNumber}\n\n"
                                ."Payment ke baad receipt/screenshot bhej dein.\n"
                                .'Payment verify hone ke baad order confirm hoga.';
                        } elseif ($canonicalMethod === 'bank_transfer') {
                            $bankName = $methodConfig['bank_name'] ?? '';
                            $accTitle = $methodConfig['account_title'] ?? '';
                            $accNumber = $methodConfig['account_number'] ?? '';
                            $iban = $methodConfig['iban'] ?? '';
                            $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                                ."Bank Transfer Details:\n"
                                ."Bank: {$bankName}\n"
                                ."Account Title: {$accTitle}\n"
                                ."Account Number: {$accNumber}"
                                .($iban ? "\nIBAN: {$iban}" : '')."\n\n"
                                ."Payment ke baad receipt/screenshot bhej dein.\n"
                                .'Payment verify hone ke baad order confirm hoga.';
                        } else { // COD
                            $replyText = "Order {$orderNumber} receive ho gaya hai! ✅\n"
                                ."Total Bill: {$totalAmount} PKR (Cash on Delivery).\n"
                                .'Hamari team jald tayyari shuru karegi. Shukriya!';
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
                        app(CustomerChoiceGrounder::class)
                            ->clearPendingClarification($conversation);

                        event(new MessageCreated($aiMessage));
                        event(new ConversationUpdated($conversation));

                        if (! $conversation->isTest()) {
                            $target = $conversation->canonical_reply_jid
                                ?: $conversation->remote_jid
                                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                            if ($target) {
                                SendWhatsAppMessage::dispatch(
                                    $conversation->business_id,
                                    (string) $target,
                                    $replyText,
                                    [
                                        'client_message_id' => $clientMessageId,
                                        'to_jid' => (string) $target,
                                    ]
                                );
                            }
                        }

                        return;
                    }
                }
            }

            // 6. Payment Receipt Interceptor for manual payments (P0-40) - Only intercept images & documents
            $isAudioOrVoice = (
                $message->message_type === 'audio' ||
                $message->message_type === 'voice' ||
                ($message->metadata['media_type'] ?? null) === 'audio' ||
                ! empty($message->metadata['audio_base64']) ||
                ! empty($message->metadata['voice_file_path']) ||
                str_starts_with((string) $message->content, '🎤')
            );

            $isMediaMessage = ! $isAudioOrVoice && (
                $message->message_type === 'image' ||
                $message->message_type === 'document' ||
                ! empty($message->metadata['image_base64']) ||
                ! empty($message->metadata['doc_base64']) ||
                ! empty($message->metadata['media_path'])
            );

            if ($isMediaMessage) {
                $manualPaymentMethods = ['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank'];
                $cutoff = now()->subHours(48);

                // 1. Prefer current conversation order
                $pendingOrder = RestaurantOrder::where('business_id', $conversation->business_id)
                    ->where('conversation_id', $conversation->id)
                    ->whereIn('payment_method', $manualPaymentMethods)
                    ->whereIn('payment_status', ['awaiting_receipt', 'rejected', 'pending'])
                    ->where('status', '!=', 'cancelled')
                    ->where('created_at', '>=', $cutoff)
                    ->latest()
                    ->first();

                // 2. Fallback to customer's unique eligible order within bounded 48h window
                if (! $pendingOrder && ! $conversation->isTest() && $conversation->customer_id) {
                    $eligibleOrders = RestaurantOrder::where('business_id', $conversation->business_id)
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
                                'action' => 'receipt_order_disambiguation',
                                'eligible_order_numbers' => $eligibleOrders->pluck('order_number')->all(),
                                'is_deterministic' => true,
                            ],
                        ]);

                        event(new MessageCreated($aiMessage));
                        event(new ConversationUpdated($conversation));

                        if (! $conversation->isTest()) {
                            $target = $conversation->canonical_reply_jid
                                ?: $conversation->remote_jid
                                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                            if ($target) {
                                SendWhatsAppMessage::dispatch(
                                    $conversation->business_id,
                                    (string) $target,
                                    $replyText,
                                    [
                                        'client_message_id' => $clientMessageId,
                                        'to_jid' => (string) $target,
                                    ]
                                );
                            }
                        }

                        return;
                    }
                }

                if ($pendingOrder) {
                    $receiptPath = $message->metadata['media_path'] ?? null;
                    if (! $receiptPath && ! empty($message->metadata['image_base64'])) {
                        $storage = app(PaymentReceiptStorageService::class);
                        $receiptPath = $storage->storeBase64($message->metadata['image_base64'], $conversation->business_id, $pendingOrder->id);
                    }

                    $pendingOrder->update([
                        'payment_receipt_path' => $receiptPath,
                        'payment_status' => 'verification_pending',
                        'payment_rejection_reason' => null,
                        'payment_rejected_at' => null,
                    ]);

                    $conversation->update([
                        'ai_status' => 'awaiting_payment_verification',
                        'last_message_preview' => 'Receipt receive ho gayi hai. Payment verification pending hai.',
                        'last_message_at' => now(),
                    ]);

                    $replyText = 'Receipt receive ho gayi hai. Payment verification pending hai.';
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

                    if (! $conversation->isTest()) {
                        $target = $conversation->canonical_reply_jid
                            ?: $conversation->remote_jid
                            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                        if ($target) {
                            SendWhatsAppMessage::dispatch(
                                $conversation->business_id,
                                (string) $target,
                                $replyText,
                                [
                                    'client_message_id' => $clientMessageId,
                                    'to_jid' => (string) $target,
                                ]
                            );
                        }
                    }

                    return;
                } else {
                    // Safe response when no eligible pending order exists (Requirement 6: No false claim)
                    $replyText = 'Image receive ho gayi hai, lekin is waqt aap ka koi pending order record nahi hai. Naya order place karne ke liye items batayein.';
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

                    if (! $conversation->isTest()) {
                        $target = $conversation->canonical_reply_jid
                            ?: $conversation->remote_jid
                            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                        if ($target) {
                            SendWhatsAppMessage::dispatch(
                                $conversation->business_id,
                                (string) $target,
                                $replyText,
                                [
                                    'client_message_id' => $clientMessageId,
                                    'to_jid' => (string) $target,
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
                if (in_array(($result['error_code'] ?? null), [
                    BusinessApiCredentialRequiredException::ERROR_CODE,
                    BusinessApiRuntimeNotEnabledException::ERROR_CODE,
                    'billing_configuration_required',
                    AiMeteringUnavailableException::ERROR_CODE,
                    AiProviderAttemptFinalizationException::ERROR_CODE,
                ], true)) {
                    Log::warning("AI runtime halted for conversation {$conversation->id}: configuration or durable provider execution is unavailable.");
                    $conversation->update(['ai_status' => 'needs_attention']);
                    event(new ConversationUpdated($conversation));

                    return;
                }

                $errorMsg = SensitiveDataRedactor::redact((string) ($result['error'] ?? 'unknown_error'));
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
                $alertText = '⚠️ SYSTEM ALERT: AI error encountered ('.Str::limit($errorMsg, 100).'). Action required by store owner!';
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
                    ? '⚠️ Maazrat, system par temporary load hai. Barah-e-karam thori der baad dobara try karein. 🙏'
                    : 'Maazrat, thora technical issue aaya hai. Barah-e-karam dobara try karein. 🙏';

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

                if (! $conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                    if ($target) {
                        SendWhatsAppMessage::dispatch(
                            $conversation->business_id,
                            (string) $target,
                            $fallbackReply,
                            [
                                'client_message_id' => $fallbackClientMsgId,
                                'to_jid' => (string) $target,
                            ]
                        );
                    }
                }

                return;
            }

            // 5. Handle Human Takeover / Attention
            if (! empty($result['handoff_required'])) {
                $conversation->update(['ai_status' => 'needs_attention']);
                $systemAlertMsg = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => (string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'system',
                    'content' => '⚠️ SYSTEM ALERT: AI requested human takeover for this chat.',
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
            if (! empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    if (($trace['tool'] ?? '') === 'Browse_Catalog') {
                        $resData = $trace['result'] ?? [];
                        if (! empty($resData['has_flyer_images']) && ! empty($resData['flyer_images'])) {
                            $flyerImages = $resData['flyer_images'];
                        }
                    }
                }
            }

            // Suppress duplicate flyer images if flyer was already sent in this conversation
            // and customer is not explicitly requesting the menu flyer (e.g. "menu share krdo", "menu dikhao")
            if (! empty($flyerImages)) {
                $isAudioMessage = $message->message_type === 'audio' || str_starts_with((string) $message->content, '🎤');
                $isExplicitMenuRequest = $isAudioMessage || (bool) preg_match('/(menu|flyer|card|catalog|catalogue|rate list|price list|bhejo|share)/i', (string) $message->content);
                $alreadySentFlyer = Message::where('conversation_id', $conversation->id)
                    ->where('direction', 'outbound')
                    ->where('message_type', 'image')
                    ->exists();

                if ($alreadySentFlyer && ! $isExplicitMenuRequest) {
                    Log::info("Suppressing duplicate menu flyer re-sending for conversation {$conversation->id} on item query.");
                    $flyerImages = [];
                }
            }

            // Clean reply text and apply defense-in-depth sanitization for private media URLs
            $replyText = (string) ($result['reply'] ?? '');
            $replyText = preg_replace('/https?:\/\/[^\s]*orderpilot-media-[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/https?:\/\/[^\s]*X-Amz-Signature=[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/https?:\/\/[^\s]*X-Amz-Credential=[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/https?:\/\/[^\s]*X-Amz-Security-Token=[^\s]*/i', '', $replyText);

            if (! empty($flyerImages)) {
                $replyText = preg_replace('/https?:\/\/[^\s]+/', '', $replyText);
            }

            $replyText = trim(preg_replace('/\n\s*\n/', "\n", $replyText));
            if (trim($replyText) === '') {
                $replyText = ! empty($flyerImages) ? 'Yeh raha hamara menu! 📜' : 'Ji bilkul! Aap ki khidmat mein hazir hain.';
            }

            // Re-check handling_mode and blocked state before persisting and dispatching AI reply (AI Race Safety)
            $freshConversation = Conversation::find($conversation->id);
            if (! $freshConversation || $freshConversation->isBlocked() || $freshConversation->handling_mode !== 'ai') {
                Log::info("ProcessConversationMessage: Outgoing AI response suppressed because conversation {$conversation->id} switched to '{$freshConversation?->handling_mode}' or was blocked during processing.");

                return;
            }

            // Stale-turn protection: If a newer inbound customer message exists and this response is non-mutating, suppress obsolete reply
            if (! $this->isMutationResponse($result) && $this->isStaleTurn($conversation, $message)) {
                Log::info("ProcessConversationMessage: Suppressing stale non-mutating AI reply for obsolete turn on conversation {$conversation->id}.");
                $conversation->update(['ai_status' => 'idle']);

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
                    'target_language' => $result['target_language'] ?? null,
                    'question_echo_removed' => (bool) ($result['question_echo_removed'] ?? false),
                    'quality_repair_attempted' => (bool) ($result['quality_repair_attempted'] ?? false),
                    'quality_repair_succeeded' => (bool) ($result['quality_repair_succeeded'] ?? false),
                    'quality_failure_reason' => $result['quality_failure_reason'] ?? null,
                    'quality_degraded' => ! empty($result['quality_degraded']) || ! empty($result['handoff_required']),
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

            // 9. Create flyer image/document messages in Inbox for BOTH test and WhatsApp conversations
            $flyerService = app(MenuFlyerService::class);
            foreach ($flyerImages as $flyer) {
                $logicalMediaType = $flyer['media_type'] ?? $flyerService->normalizeMediaType($flyer['extension'] ?? null, $flyer['mime_type'] ?? null);
                $safeContent = $logicalMediaType === 'document' ? '[Menu flyer document]' : '[Menu flyer image]';

                $mediaClientMsgId = (string) Str::uuid();
                $mediaMsg = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => $mediaClientMsgId,
                    'direction' => 'outbound',
                    'sender_type' => 'ai',
                    'message_type' => $logicalMediaType,
                    'content' => $safeContent,
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'flyer_id' => $flyer['id'] ?? null,
                        'storage_disk' => $flyer['storage_disk'] ?? $flyerService->getDefaultDisk(),
                        'file_path' => $flyer['file_path'] ?? null,
                        'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                        'media_type' => $logicalMediaType,
                        'original_name' => $flyer['name'] ?? null,
                    ],
                ]);

                event(new MessageCreated($mediaMsg));

                // External SendWhatsAppMessage dispatch ONLY if NOT a test conversation
                if (! $conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                    if ($target) {
                        // Generate fresh temporary presigned URL AT SEND TIME for transport
                        $freshMediaUrl = ! empty($flyer['storage_disk']) && ! empty($flyer['file_path'])
                            ? $flyerService->generateUrl($flyer['storage_disk'], $flyer['file_path'])
                            : ($flyer['url'] ?? null);

                        SendWhatsAppMessage::dispatch(
                            $conversation->business_id,
                            (string) $target,
                            '',
                            [
                                'client_message_id' => $mediaClientMsgId,
                                'to_jid' => (string) $target,
                                'media_url' => $freshMediaUrl,
                                'media_type' => $logicalMediaType,
                                'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                                'original_name' => $flyer['name'] ?? null,
                            ]
                        );
                    }
                }
            }

            // 10. Dispatch WhatsApp Outbound Text Delivery (Only if NOT a test conversation)
            if (! $conversation->isTest()) {
                $target = $conversation->canonical_reply_jid
                    ?: $conversation->remote_jid
                    ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                    ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                if ($target) {
                    SendWhatsAppMessage::dispatch(
                        $conversation->business_id,
                        (string) $target,
                        $replyText,
                        [
                            'client_message_id' => $clientMessageId,
                            'to_jid' => (string) $target,
                        ]
                    );
                }
            }
        });
    }

    private function sendDeterministicReply(Conversation $conversation, string $replyText, array $metadata = []): void
    {
        $clientMessageId = (string) Str::uuid();
        $aiMessage = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMessageId,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => $replyText,
            'status' => $conversation->isTest() ? 'sent' : 'queued',
            'metadata' => $metadata,
        ]);

        $conversation->update([
            'last_message_preview' => Str::limit($replyText, 120),
            'last_message_at' => now(),
        ]);

        event(new MessageCreated($aiMessage));
        event(new ConversationUpdated($conversation));

        if (! $conversation->isTest()) {
            $target = $conversation->canonical_reply_jid
                ?: $conversation->remote_jid
                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

            if ($target) {
                SendWhatsAppMessage::dispatch($conversation->business_id, (string) $target, $replyText, [
                    'client_message_id' => $clientMessageId,
                    'to_jid' => (string) $target,
                ]);
            }
        }
    }

    private function isStaleTurn(Conversation $conversation, Message $message): bool
    {
        return Message::where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->where('id', '!=', $message->id)
            ->where(function ($q) use ($message) {
                $q->where('created_at', '>', $message->created_at)
                    ->orWhere(function ($q2) use ($message) {
                        $q2->where('created_at', '=', $message->created_at)
                            ->where('id', '>', $message->id);
                    });
            })
            ->exists();
    }

    private function isMutationResponse(?array $result = null, array $context = []): bool
    {
        if (! empty($context['is_mutation'])) {
            return true;
        }

        if ($result === null) {
            return false;
        }

        $mutatingTools = [
            'Add_To_Cart',
            'Add_Deal_To_Cart',
            'Update_Quantity',
            'Update_Cart_Addons',
            'Remove_From_Cart',
            'Create_Order',
        ];

        $usedTools = $result['used_tools'] ?? [];

        return count(array_intersect($usedTools, $mutatingTools)) > 0;
    }
}
