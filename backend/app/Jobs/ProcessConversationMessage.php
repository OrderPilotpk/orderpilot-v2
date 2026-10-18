<?php

namespace App\Jobs;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Runtime\BusinessApiRuntimeNotEnabledException;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\CommercialBilling\CommercialOrderIntakeGuard;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AiRun;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\WhatsAppConnection;
use App\Services\BusinessPaymentMethodService;
use App\Services\PaymentReceiptStorageService;
use App\Services\SensitiveDataRedactor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessConversationMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 180;
    public const MAX_DEFER_COUNT = 5;

    public function __construct(
        public string $conversationId,
        public string $messageId,
        public int $deferCount = 0
    ) {}

    // Must outlive the database queue retry window. A slow provider call may
    // legitimately take several minutes; expiring this lease sooner lets the
    // same turn be claimed a second time.
    private const TURN_LEASE_SECONDS = 300;

    public function handle(ChatbotEngine $engine): void
    {
        $lockKey = "lock:conversation:{$this->conversationId}";
        $turnClaim = null;
        $completedNormally = false;

        // Use atomic lock to serialize messages per conversation
        try {
            Cache::lock($lockKey, self::TURN_LEASE_SECONDS)->block(30, function () use ($engine, &$turnClaim) {
                $conversation = Conversation::with(['business', 'customer'])->find($this->conversationId);
                $message = Message::find($this->messageId);

                if (! $conversation || ! $message) {
                    Log::warning('ProcessConversationMessage aborted: Conversation or message not found', [
                        'conversation_id' => $this->conversationId,
                        'message_id' => $this->messageId,
                    ]);

                    return;
                }

                $turnClaim = $this->claimInboundTurn($conversation, $message);
                $conversation->refresh();
                if (($turnClaim['state'] ?? null) === 'defer') {
                    // A database queue release consumes an attempt each time it is
                    // reserved. Under FIFO contention that can exhaust --tries
                    // before this inbound message is ever processed. Schedule a
                    // new queue record for the same durable message identity
                    // instead; claimInboundTurn still fences duplicates.
                    $this->deferTurn($turnClaim['expected_sequence'] ?? null);

                    return;
                }

                if (($turnClaim['state'] ?? null) === 'already_processed') {
                    Log::info("ProcessConversationMessage: duplicate completed turn skipped for message {$message->id}.");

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

            // 3. Check WhatsApp connection state for non-test conversations
            $connection = null;
            if (! $conversation->isTest()) {
                $targetConnectionId = $message->metadata['connection_id']
                    ?? $conversation->metadata['connection_id']
                    ?? null;

                if ($targetConnectionId) {
                    $connection = WhatsAppConnection::where('business_id', $conversation->business_id)->find($targetConnectionId);
                    if (! $connection) {
                        Log::warning("Skipping AI: Target WhatsApp connection {$targetConnectionId} not found for business {$conversation->business_id}.");

                        return;
                    }
                } else {
                    $connections = WhatsAppConnection::where('business_id', $conversation->business_id)->get();
                    if ($connections->isEmpty()) {
                        Log::info("Skipping AI: No WhatsApp connection found for business {$conversation->business_id}.");

                        return;
                    }
                    if ($connections->count() === 1) {
                        $connection = $connections->first();
                    } else {
                        Log::warning("Skipping AI: Ambiguous connection ownership for business {$conversation->business_id} with {$connections->count()} connections and no target connection_id.");

                        return;
                    }
                }

                if ($connection->status !== 'connected') {
                    Log::info("Skipping AI: WhatsApp connection {$connection->id} for business {$conversation->business_id} is not connected (status: {$connection->status}).");

                    return;
                }

                if (empty($conversation->metadata['connection_id'])) {
                    $convMeta = $conversation->metadata ?? [];
                    $convMeta['connection_id'] = (string) $connection->id;
                    $conversation->update(['metadata' => $convMeta]);
                }
            }

            if (! $conversation->business->isAiEnabled()) {
                Log::warning("ProcessConversationMessage: Business {$conversation->business_id} has AI disabled/unconfigured. Setting needs_attention and sending fallback.");
                $conversation->update(['ai_status' => 'needs_attention']);

                $existingAlert = Message::where('conversation_id', $conversation->id)
                    ->where('sender_type', 'system')
                    ->where('metadata->is_system_alert', true)
                    ->where('created_at', '>=', now()->subMinutes(15))
                    ->exists();

                if (! $existingAlert) {
                    $systemAlertMsg = Message::create([
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'client_message_id' => (string) Str::uuid(),
                        'direction' => 'outbound',
                        'sender_type' => 'system',
                        'content' => '⚠️ SYSTEM ALERT: AI is disabled or unconfigured for this business. Action required by store owner!',
                        'status' => 'sent',
                        'metadata' => [
                            'sender_name' => 'System Alert',
                            'is_system_alert' => true,
                            'error_type' => 'ai_disabled',
                            'source_message_id' => (string) $message->id,
                        ],
                    ]);
                    event(new MessageCreated($systemAlertMsg));
                }
                event(new ConversationUpdated($conversation));

                $this->sendDeterministicReply($conversation, 'Maazrat, hamara automated system is waqt unavailable hai. Hamari team jald aap se rabta karegi. 🙏', [
                    'error_type' => 'ai_disabled',
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);

                return;
            }

            // 4. Prevent duplicate AI run or duplicate reply for this message
            $existingRun = AiRun::where('conversation_id', $conversation->id)
                ->where('message_id', $message->id)
                ->where('status', 'completed')
                ->first();

            $alreadyAnswered = Message::where('conversation_id', $conversation->id)
                ->where('direction', 'outbound')
                ->whereIn('sender_type', ['ai', 'agent'])
                ->where(function ($q) use ($message) {
                    $q->where('metadata->source_message_id', (string) $message->id)
                        ->orWhere('metadata->reply_to_message_id', (string) $message->id);
                })
                ->exists();

            if ($existingRun || $alreadyAnswered) {
                Log::info("Duplicate AI run/reply skipped for message: {$message->id}");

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

                $this->sendDeterministicReply($conversation, $replyText, [
                    'intent' => 'reset_cart',
                    'is_deterministic' => true,
                ]);

                return;
            }

            $trimmedContent = trim((string) $message->content);
            $cart = Cart::where('business_id', $conversation->business_id)
                ->where('conversation_id', $conversation->id)
                ->where('status', 'active')
                ->with(['items', 'customer'])
                ->first();

            $grounder = app(CustomerChoiceGrounder::class);
            $addressGrounder = app(DeliveryAddressGrounder::class);
            $confirmationGuard = app(OrderConfirmationGuard::class);

            // 4.1 Deterministic Final-Confirmation Interceptor
            $pendingConfirmation = $confirmationGuard->getPending($conversation);
            if ($pendingConfirmation && ($pendingConfirmation['state'] ?? '') === OrderConfirmationGuard::STATE_AWAITING) {
                if ($confirmationGuard->isExplicitRejection($trimmedContent)) {
                    $confirmationGuard->clear($conversation);
                    $replyText = 'Aap ka order confirm nahi kiya gaya. Aap ki cart mehfooz hai, aap items edit ya naya order place kar sakte hain.';
                    $this->sendDeterministicReply($conversation, $replyText, [
                        'intent' => 'order_confirmation_rejected',
                        'is_deterministic' => true,
                    ]);

                    return;
                }

                if ($confirmationGuard->isExplicitConfirmation($trimmedContent)) {
                    $orderResult = app(CreateOrderTool::class)->execute([], [
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'incoming_message_id' => $message->id,
                        'incoming_text' => $message->content,
                    ]);
                    $validator = app(CatalogFactualValidator::class);
                    $toolTraces = [[
                        'tool' => 'Create_Order',
                        'result' => $orderResult,
                    ]];
                    $validationContext = [
                        'business_id' => (string) $conversation->business_id,
                        'conversation_id' => (string) $conversation->id,
                    ];
                    $verifiedOrder = ! empty($orderResult['success'])
                        ? $validator->verifyPersistedOrder((string) $conversation->business_id, (string) $conversation->id, $orderResult)
                        : null;

                    if (! $verifiedOrder) {
                        $validation = $validator->validate(
                            'Is waqt order confirm nahi ho saka. Barah-e-karam dobara koshish karein.',
                            $trimmedContent,
                            $validationContext,
                            $toolTraces
                        );

                        $this->sendDeterministicReply($conversation, $validation['reply'], [
                            'intent' => 'order_creation_failed',
                            'is_deterministic' => true,
                            'factual_validation_status' => $validation['status'],
                        ]);

                        return;
                    }

                    $canonicalMethod = (string) $verifiedOrder->payment_method;
                    $orderNumber = (string) $verifiedOrder->order_number;
                    $totalAmount = number_format((float) $verifiedOrder->total, 0);

                    if (in_array($canonicalMethod, ['easypaisa', 'jazzcash', 'bank_transfer'], true)) {
                        $paymentService = app(BusinessPaymentMethodService::class);
                        $paymentResolution = $paymentService->resolve($conversation->business);
                        $methodConfig = collect($paymentResolution['methods'])->firstWhere('code', $canonicalMethod);
                        $accTitle = $methodConfig['account_title'] ?? '';
                        $accNumber = $methodConfig['account_number'] ?? '';
                        $bankName = $methodConfig['bank_name'] ?? '';
                        $iban = $methodConfig['iban'] ?? '';

                        $methodDetails = match ($canonicalMethod) {
                            'easypaisa' => "EasyPaisa Account Details:\nAccount Title: {$accTitle}\nAccount Number: {$accNumber}",
                            'jazzcash' => "JazzCash Account Details:\nAccount Title: {$accTitle}\nAccount Number: {$accNumber}",
                            'bank_transfer' => "Bank Transfer Details:\nBank: {$bankName}\nAccount Title: {$accTitle}\nAccount Number: {$accNumber}".($iban ? "\nIBAN: {$iban}" : ''),
                        };

                        $replyText = "Order {$orderNumber} note ho gaya hai! Total: {$totalAmount} PKR.\n\n"
                            ."{$methodDetails}\n\n"
                            ."Payment ke baad receipt/screenshot bhej dein.\n"
                            .'Payment verify hone ke baad order confirm hoga.';
                    } else {
                        $replyText = "Order {$orderNumber} receive ho gaya hai! ✅\n"
                            ."Total Bill: {$totalAmount} PKR (Cash on Delivery).\n"
                            .'Hamari team jald tayyari shuru karegi. Shukriya!';
                    }

                    $validation = $validator->validate($replyText, $trimmedContent, $validationContext, $toolTraces);

                    $this->sendDeterministicReply($conversation, $validation['reply'], [
                        'intent' => 'order_created',
                        'source_message_id' => (string) $message->id,
                        'reply_to_message_id' => (string) $message->id,
                        'payment_method' => $canonicalMethod,
                        'order_id' => (string) $verifiedOrder->id,
                        'order_number' => $orderNumber,
                        'total' => (float) $verifiedOrder->total,
                        'is_deterministic' => true,
                        'factual_validation_status' => $validation['status'],
                    ]);

                    return;
                }
            }

            // 4.2 Cart read query interceptor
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

            // 4.3 Variant Selection Interceptor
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
                        $mutationTraces = [[
                            'tool' => 'Add_To_Cart',
                            'result' => $mutation,
                        ]];
                        $plan = $conversation->fresh()->metadata['pending_order_plan'] ?? null;
                        $planCreatedAt = null;
                        if (is_array($plan) && ! empty($plan['created_at'])) {
                            try {
                                $planCreatedAt = Carbon::parse($plan['created_at']);
                            } catch (\Throwable) {
                                $planCreatedAt = null;
                            }
                        }
                        $isActivePlan = $planCreatedAt?->greaterThanOrEqualTo(now()->subMinutes(CustomerChoiceGrounder::PENDING_CLARIFICATION_TTL_MINUTES)) ?? false;
                        $planIntents = $plan['intents'] ?? [];
                        $isPlanForResolvedVariant = $isActivePlan && collect($planIntents)->contains(
                            fn ($intent) => ($intent['state'] ?? '') === 'awaiting_variant'
                                && (string) ($intent['menu_item_id'] ?? '') === (string) $pendingItem->id
                        );
                        if ($isPlanForResolvedVariant) {
                            foreach ($planIntents as $intent) {
                                if (($intent['state'] ?? '') !== 'pending' || ! empty($intent['requires_variant'])) {
                                    continue;
                                }

                                $siblingItemId = (string) ($intent['menu_item_id'] ?? '');
                                $siblingQuantity = (int) ($intent['quantity'] ?? 0);
                                $siblingItem = Str::isUuid($siblingItemId)
                                    ? MenuItem::where('business_id', $conversation->business_id)
                                        ->whereKey($siblingItemId)
                                        ->where('is_available', true)
                                        ->first()
                                    : null;

                                if (! $siblingItem || $siblingQuantity < 1) {
                                    continue;
                                }

                                $siblingMutation = app(AddToCartTool::class)->execute([
                                    'item_id' => (string) $siblingItem->id,
                                    'quantity' => $siblingQuantity,
                                ], [
                                    'business_id' => $conversation->business_id,
                                    'conversation_id' => $conversation->id,
                                    'trusted_programmatic_context' => true,
                                ]);

                                if (! empty($siblingMutation['success'])) {
                                    $siblingName = (string) ($siblingMutation['added_item']['name'] ?? '');
                                    if ($siblingName !== '') {
                                        $autoAddedNames[] = $siblingName;
                                    }
                                    $receiptMutation = $siblingMutation;
                                    $mutationTraces[] = [
                                        'tool' => 'Add_To_Cart',
                                        'result' => $siblingMutation,
                                    ];
                                }
                            }

                            $freshConversation = $conversation->fresh();
                            $metadata = $freshConversation->metadata ?? [];
                            unset($metadata['pending_order_plan']);
                            $freshConversation->metadata = $metadata;
                            $freshConversation->save();
                            $conversation->metadata = $metadata;
                        }

                        $itemName = $mutation['added_item']['name'] ?? $pendingItem->name;
                        $variantName = $mutation['added_item']['variant'] ?? $resolvedVariant['variant']->name;
                        $siblingText = $autoAddedNames !== [] ? ' '.implode(', ', $autoAddedNames).' bhi note kar liya hai.' : '';
                        $replyText = "{$itemName} ({$variantName}) cart mein add kar diya hai.{$siblingText} Total: Rs ".number_format((float) ($receiptMutation['total'] ?? 0), 0).'.';
                        $validation = app(CatalogFactualValidator::class)->validate($replyText, $trimmedContent, [
                            'business_id' => (string) $conversation->business_id,
                            'conversation_id' => (string) $conversation->id,
                        ], array_reverse($mutationTraces));
                        $this->sendDeterministicReply($conversation, $validation['reply'], [
                            'intent' => 'variant_clarification_resolved',
                            'is_deterministic' => true,
                            'factual_validation_status' => $validation['status'],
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

            // 5. Deterministic Payment Selection Interceptor (Prepares Final Confirmation, DOES NOT PLACE ORDER)
            $pendingClarification = $conversation->metadata['pending_clarification'] ?? null;
            $isAwaitingPaymentMethod = is_array($pendingClarification)
                && ($pendingClarification['type'] ?? null) === 'payment_selection';

            if ($isAwaitingPaymentMethod && $cart && $cart->items->isNotEmpty()) {
                if ($conversation->business && app(CommercialOrderIntakeGuard::class)->isRestricted($conversation->business)) {
                    $this->sendDeterministicReply($conversation, 'New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly.', [
                        'intent' => 'ordering_temporarily_unavailable',
                        'is_deterministic' => true,
                    ]);

                    return;
                }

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
                    $this->sendDeterministicReply($conversation, $replyText, [
                        'intent' => 'payment_method_selection_required',
                        'is_deterministic' => true,
                    ]);

                    return;
                }

                if ($canonicalMethod !== null) {
                    // Resolve canonical fulfillment mode: preserve selected mode, DO NOT force delivery
                    $groundedFulfillment = $grounder->resolveGroundedFulfillment($trimmedContent, $conversation, $conversation->business, null);
                    if (! $groundedFulfillment) {
                        $replyText = 'Barah-e-karam batayein ke aap delivery karwana chahte hain ya khud pickup karenge?';
                        $this->sendDeterministicReply($conversation, $replyText, [
                            'intent' => 'fulfillment_selection_required',
                            'error' => 'FULFILLMENT_SELECTION_REQUIRED',
                            'is_deterministic' => true,
                        ]);

                        return;
                    }

                    $fulfillmentType = $groundedFulfillment['fulfillment_type'];

                    $deliveryAddress = null;
                    $deliveryAddressSource = null;

                    if ($fulfillmentType === 'delivery') {
                        $grounding = $addressGrounder->ground($conversation, $cart->customer, null, $trimmedContent, false, $cart);
                        if (! $grounding['grounded']) {
                            $replyText = 'Barah-e-karam apna delivery address bata dein taake order tayyar kiya ja sake.';
                            $this->sendDeterministicReply($conversation, $replyText, [
                                'intent' => 'delivery_address_required',
                                'is_deterministic' => true,
                            ]);

                            return;
                        }
                        $deliveryAddress = $grounding['address'];
                        $deliveryAddressSource = $grounding['source'];
                    } else {
                        $fulfillmentType = 'pickup';
                        $deliveryAddress = 'Pickup / Counter';
                        $deliveryAddressSource = null;
                    }

                    // Calculate authoritative checkout summary
                    $cartService = app(RestaurantCartService::class);
                    if ($fulfillmentType === 'delivery' && ! empty($deliveryAddress)) {
                        $cart = $cartService->recalculateTotals($cart, $deliveryAddress);
                    }

                    $subtotal = (float) $cart->subtotal;
                    $deliveryFee = $fulfillmentType === 'pickup' ? 0.00 : (float) $cart->delivery_fee;
                    $discount = (float) $cart->discount;
                    $total = $fulfillmentType === 'pickup'
                        ? max(0.00, round($subtotal - $discount, 2))
                        : (float) $cart->total;

                    // Prepare final confirmation guard state (Does NOT place order yet)
                    $snapshot = $confirmationGuard->prepare($conversation, $cart, [
                        'subtotal' => $subtotal,
                        'delivery_fee' => $deliveryFee,
                        'discount' => $discount,
                        'total' => $total,
                        'fulfillment_type' => $fulfillmentType,
                        'delivery_address' => $deliveryAddress,
                        'delivery_address_source' => $deliveryAddressSource,
                        'payment_method' => $canonicalMethod,
                    ], $message->id);

                    $methodName = $methodConfig['name'] ?? strtoupper($canonicalMethod);
                    $locationLine = $fulfillmentType === 'delivery'
                        ? "Delivery Address: {$deliveryAddress}\nDelivery Fee: PKR {$deliveryFee}"
                        : 'Fulfillment: Self-Pickup / Counter';

                    $replyText = "Order Summary:\n"
                        ."Subtotal: PKR {$subtotal}\n"
                        ."{$locationLine}\n"
                        ."Payment Method: {$methodName}\n"
                        ."Total Bill: PKR {$total}\n\n"
                        .'Kya main aap ka order confirm kar doon?';

                    $this->dispatchCheckoutSummaryPrompt($conversation, $replyText, (string) $snapshot['snapshot_id'], [
                        'intent' => 'final_confirmation_required',
                        'is_deterministic' => true,
                        'pending_confirmation' => $confirmationGuard->sanitizeSnapshotForExposure($snapshot),
                    ]);

                    $grounder->clearPendingClarification($conversation);

                    return;
                }
            }

            // 6. Payment Receipt Interceptor for manual payments (Only intercept images & documents)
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

                // 2. Fallback to customer's unique eligible order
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
                        $this->sendDeterministicReply($conversation, $replyText, [
                            'action' => 'receipt_order_disambiguation',
                            'eligible_order_numbers' => $eligibleOrders->pluck('order_number')->all(),
                            'is_deterministic' => true,
                        ]);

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
                    $this->sendDeterministicReply($conversation, $replyText, [
                        'intent' => 'payment_verification_required',
                        'notification_title' => 'Payment Verification Required',
                        'order_id' => $pendingOrder->id,
                        'order_number' => $pendingOrder->order_number,
                        'customer' => $conversation->customer?->name ?? 'Customer',
                        'total' => (float) $pendingOrder->total,
                        'receipt_available' => true,
                        'is_deterministic' => true,
                    ]);

                    return;
                } else {
                    $replyText = 'Image receive ho gayi hai, lekin is waqt aap ka koi pending order record nahi hai. Naya order place karne ke liye items batayein.';
                    $this->sendDeterministicReply($conversation, $replyText, [
                        'intent' => 'no_pending_order_for_receipt',
                        'is_deterministic' => true,
                    ]);

                    return;
                }
            }

            // 7. Call Chatbot Engine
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

                // Deduplicate system alert: only create if no alert exists within recent 15 minutes
                $existingAlert = Message::where('conversation_id', $conversation->id)
                    ->where('sender_type', 'system')
                    ->where('metadata->is_system_alert', true)
                    ->where('created_at', '>=', now()->subMinutes(15))
                    ->exists();

                if (! $existingAlert) {
                    $systemAlertMsg = Message::create([
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'client_message_id' => (string) Str::uuid(),
                        'direction' => 'outbound',
                        'sender_type' => 'system',
                        'content' => '⚠️ SYSTEM ALERT: AI error encountered ('.Str::limit($errorMsg, 100).'). Action required by store owner!',
                        'status' => 'sent',
                        'metadata' => [
                            'sender_name' => 'System Alert',
                            'is_system_alert' => true,
                            'error_type' => $isQuotaError ? 'quota_exceeded' : 'ai_failure',
                            'raw_error' => $errorMsg,
                            'source_message_id' => (string) $message->id,
                        ],
                    ]);
                    event(new MessageCreated($systemAlertMsg));
                }
                event(new ConversationUpdated($conversation));

                $fallbackReply = $isQuotaError
                    ? '⚠️ Maazrat, system par temporary load hai. Barah-e-karam thori der baad dobara try karein. 🙏'
                    : 'Maazrat, thora technical issue aaya hai. Barah-e-karam dobara try karein. 🙏';

                $this->sendDeterministicReply($conversation, $fallbackReply, [
                    'error_type' => $isQuotaError ? 'quota_exceeded' : 'ai_failure',
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);

                return;
            }

            // 8. Handle Human Takeover / Attention
            if (! empty($result['handoff_required'])) {
                $allowTakeover = (bool) ($conversation->business?->metadata['allow_human_takeover'] ?? true);
                $convUpdates = ['ai_status' => 'needs_attention'];
                if ($allowTakeover) {
                    $convUpdates['handling_mode'] = 'human';
                }
                $conversation->update($convUpdates);

                $existingHandoffAlert = Message::where('conversation_id', $conversation->id)
                    ->where('sender_type', 'system')
                    ->where('metadata->is_system_alert', true)
                    ->where('created_at', '>=', now()->subMinutes(15))
                    ->exists();

                if (! $existingHandoffAlert) {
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
                            'source_message_id' => (string) $message->id,
                        ],
                    ]);
                    event(new MessageCreated($systemAlertMsg));
                }
                event(new ConversationUpdated($conversation));

                // On authorized handoff, create and dispatch exactly one safe customer acknowledgement
                if ($allowTakeover) {
                    $alreadyAcknowledged = Message::where('conversation_id', $conversation->id)
                        ->where('direction', 'outbound')
                        ->where('metadata->is_handoff_acknowledgement', true)
                        ->where('metadata->source_message_id', (string) $message->id)
                        ->exists();

                    if (! $alreadyAcknowledged) {
                        $ackText = 'Aap ki request staff ko forward kar di hai. Hamari team jald aap se rabta karegi. 🙏';

                        $this->sendDeterministicReply($conversation, $ackText, [
                            'is_handoff_acknowledgement' => true,
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
                            'intent' => 'human_handoff_acknowledgement',
                        ]);
                    }

                    return;
                }
            }

            // 9. Inspect tool traces for menu flyer media and checkout confirmation summary
            $flyerImages = [];
            $checkoutConfirmationTrace = null;
            if (! empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    $toolName = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                    if ($toolName === 'browsecatalog') {
                        $resData = $trace['result'] ?? [];
                        if (! empty($resData['has_flyer_images']) && ! empty($resData['flyer_images'])) {
                            $flyerImages = $resData['flyer_images'];
                        }
                    } elseif ($toolName === 'createorder') {
                        $resData = $trace['result'] ?? [];
                        if (! empty($resData['confirmation_required']) && ! empty($resData['snapshot_id'])) {
                            $checkoutConfirmationTrace = $resData;
                        }
                    }
                }
            }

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

            $replyText = (string) ($result['reply'] ?? '');
            $replyText = preg_replace('/https?:\/\/[^\s]*orderpilot-media-[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/https?:\/\/[^\s]*X-Amz-Signature=[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/https?:\/\/[^\s]*X-Amz-Credential=[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/https?:\/\/[^\s]*X-Amz-Security-Token=[^\s]*/i', '', $replyText);
            $replyText = preg_replace('/!\[.*?\]\(data:image\/[^\)]+\)/i', '', $replyText);
            $replyText = preg_replace('/<img[^>]+src=["\']data:image\/[^"\']+["\'][^>]*>/i', '', $replyText);
            $replyText = preg_replace('/data:image\/[a-zA-Z0-9.+-]+;base64,[A-Za-z0-9+\/]+={0,2}/i', '', $replyText);
            $replyText = preg_replace('/\b[A-Za-z0-9+\/]{60,}={0,2}\b/', '', $replyText);

            if (! empty($flyerImages)) {
                $replyText = preg_replace('/https?:\/\/[^\s]+/', '', $replyText);
            }

            $replyText = trim(preg_replace('/\n\s*\n/', "\n", $replyText));
            if (trim($replyText) === '') {
                $replyText = ! empty($flyerImages) ? 'Yeh raha hamara menu! 📜' : 'Ji bilkul! Aap ki khidmat mein hazir hain.';
            }

            $freshConversation = Conversation::find($conversation->id);
            if (! $freshConversation || $freshConversation->isBlocked() || $freshConversation->handling_mode !== 'ai') {
                Log::info("ProcessConversationMessage: Outgoing AI response suppressed because conversation {$conversation->id} switched to '{$freshConversation?->handling_mode}' or was blocked during processing.");

                return;
            }

            if (! $this->isMutationResponse($result) && $this->isStaleTurn($conversation, $message)) {
                Log::info("ProcessConversationMessage: Suppressing stale non-mutating AI reply for obsolete turn on conversation {$conversation->id}.");
                $conversation->update(['ai_status' => 'idle']);

                return;
            }

            $clientMessageId = (string) Str::uuid();

            // Dedicated final-summary issuance path vs normal AI reply
            if ($checkoutConfirmationTrace !== null) {
                $extraMeta = [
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
                ];

                $aiMessage = $this->dispatchCheckoutSummaryPrompt(
                    $conversation,
                    $replyText,
                    (string) $checkoutConfirmationTrace['snapshot_id'],
                    $extraMeta,
                    $clientMessageId
                );
            } else {
                // Save and dispatch standard Outbound AI Text Message
                $connectionIdStr = $connection ? (string) $connection->id : ($conversation->metadata['connection_id'] ?? null);

                $aiMessage = Message::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => $clientMessageId,
                    'direction' => 'outbound',
                    'sender_type' => 'ai',
                    'content' => $replyText,
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'source_message_id' => (string) $message->id,
                        'reply_to_message_id' => (string) $message->id,
                        'connection_id' => $connectionIdStr,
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
                        'factual_validation_status' => $result['factual_validation_status'] ?? null,
                        'factual_violations' => $result['factual_violations'] ?? [],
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

                    if (! empty($target)) {
                        try {
                            SendWhatsAppMessage::dispatch(
                                $conversation->business_id,
                                (string) $target,
                                $replyText,
                                [
                                    'client_message_id' => $clientMessageId,
                                    'to_jid' => (string) $target,
                                    'connection_id' => $connectionIdStr,
                                ]
                            );
                        } catch (\Throwable $e) {
                            Log::error("ProcessConversationMessage: WhatsApp dispatch failed for conversation {$conversation->id}: {$e->getMessage()}");
                            $aiMessage->update([
                                'status' => 'failed',
                                'metadata' => array_merge($aiMessage->metadata ?? [], [
                                    'failure_reason' => 'dispatch_exception',
                                ]),
                            ]);
                        }
                    } else {
                        Log::warning("ProcessConversationMessage: No recipient target found for conversation {$conversation->id}; message cannot be dispatched.");
                        $aiMessage->update([
                            'status' => 'failed',
                            'metadata' => array_merge($aiMessage->metadata ?? [], [
                                'failure_reason' => 'missing_recipient_target',
                            ]),
                        ]);
                    }
                }
            }

            // Flyer image/document dispatch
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
                        'connection_id' => $connectionIdStr,
                        'storage_disk' => $flyer['storage_disk'] ?? $flyerService->getDefaultDisk(),
                        'file_path' => $flyer['file_path'] ?? null,
                        'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                        'media_type' => $logicalMediaType,
                        'original_name' => $flyer['name'] ?? null,
                    ],
                ]);

                event(new MessageCreated($mediaMsg));

                if (! $conversation->isTest()) {
                    $target = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                        ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

                    if ($target) {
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
                                'connection_id' => $connectionIdStr,
                                'media_url' => $freshMediaUrl,
                                'media_type' => $logicalMediaType,
                                'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                                'original_name' => $flyer['name'] ?? null,
                            ]
                        );
                    }
                }
            }
            });
            $completedNormally = true;
        } catch (LockTimeoutException $e) {
            // Another worker owns this conversation turn. This is normal under
            // concurrent queue workers, not a customer-visible job failure.
            // Under FIFO ordering, schedule a fresh queue job with delay rather
            // than releasing this record: release increments attempts on the
            // database driver and used to turn normal lock contention into a
            // MaxAttemptsExceededException.
            Log::info("ProcessConversationMessage: conversation lock busy; deferring {$this->messageId}.", [
                'conversation_id' => $this->conversationId,
            ]);
            $this->deferTurn();

            return;
        } catch (\Throwable $e) {
            $this->releaseInboundTurnClaim($turnClaim);

            throw $e;
        } finally {
            if ($completedNormally) {
                $this->completeInboundTurnClaim($turnClaim);
            }
        }
    }

    /**
     * Dispatch an authoritative final checkout summary outbound message and record prompt issuance.
     * Common to both LLM Create_Order confirmation and deterministic payment selection interceptor.
     */
    private function dispatchCheckoutSummaryPrompt(
        Conversation $conversation,
        string $replyText,
        string $snapshotId,
        array $extraMetadata = [],
        ?string $clientMessageId = null
    ): Message {
        $confirmationGuard = app(OrderConfirmationGuard::class);
        $pending = $confirmationGuard->getPending($conversation);

        // Verify active snapshot matches and cart belongs to current business/conversation
        if (! $pending || ($pending['state'] ?? '') !== OrderConfirmationGuard::STATE_AWAITING) {
            throw new InvalidArgumentException('No active awaiting confirmation snapshot found for checkout summary dispatch.');
        }

        if (empty($pending['snapshot_id']) || $pending['snapshot_id'] !== $snapshotId) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Summary snapshot ID does not match active awaiting snapshot.');
        }

        if ((string) ($pending['business_id'] ?? '') !== (string) $conversation->business_id ||
            (string) ($pending['conversation_id'] ?? '') !== (string) $conversation->id) {
            throw new InvalidArgumentException('Confirmation snapshot belongs to another business or conversation.');
        }

        $connId = $conversation->metadata['connection_id'] ?? null;
        $clientId = $clientMessageId ?: (string) Str::uuid();
        $metadata = array_merge($extraMetadata, [
            'checkout_summary_snapshot_id' => $snapshotId,
            'is_checkout_summary' => true,
            'connection_id' => $connId,
        ]);

        $aiMessage = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientId,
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

        $promptIssuanceDispatched = false;

        if ($conversation->isTest()) {
            $promptIssuanceDispatched = true;
        } else {
            $target = $conversation->canonical_reply_jid
                ?: $conversation->remote_jid
                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

            if (! empty($target)) {
                try {
                    SendWhatsAppMessage::dispatch(
                        $conversation->business_id,
                        (string) $target,
                        $replyText,
                        [
                            'client_message_id' => $clientId,
                            'to_jid' => (string) $target,
                            'connection_id' => $connId,
                        ]
                    );
                    $promptIssuanceDispatched = true;
                } catch (\Throwable $e) {
                    Log::error("ProcessConversationMessage: WhatsApp dispatch failed for conversation {$conversation->id}: {$e->getMessage()}");
                    $aiMessage->update(['status' => 'failed']);
                    $promptIssuanceDispatched = false;
                }
            } else {
                Log::warning("ProcessConversationMessage: No recipient target found for conversation {$conversation->id}; prompt cannot be dispatched.");
                $aiMessage->update(['status' => 'failed']);
                $promptIssuanceDispatched = false;
            }
        }

        if ($promptIssuanceDispatched) {
            try {
                $confirmationGuard->markPromptIssued(
                    $conversation,
                    (string) $aiMessage->id,
                    $snapshotId,
                    Carbon::parse($aiMessage->created_at)
                );
            } catch (\Throwable $guardEx) {
                Log::warning("OrderConfirmationGuard: Failed to mark prompt issued for conversation {$conversation->id}: {$guardEx->getMessage()}");
            }
        } else {
            $confirmationGuard->markPromptIssuanceFailed(
                $conversation,
                (string) $aiMessage->id,
                $snapshotId,
                'Outbound transport dispatch failed or recipient missing'
            );
        }

        return $aiMessage;
    }

    private function sendDeterministicReply(Conversation $conversation, string $replyText, array $metadata = []): void
    {
        $freshConversation = Conversation::find($conversation->id);
        $isHandoffAck = ! empty($metadata['is_handoff_acknowledgement']);
        if (! $freshConversation || $freshConversation->isBlocked() || ($freshConversation->handling_mode !== 'ai' && ! $isHandoffAck)) {
            Log::info("ProcessConversationMessage: Outgoing deterministic AI response suppressed because conversation {$conversation->id} switched to '{$freshConversation?->handling_mode}' or was blocked.");

            return;
        }

        $connId = $metadata['connection_id'] ?? $conversation->metadata['connection_id'] ?? null;
        if ($connId && empty($metadata['connection_id'])) {
            $metadata['connection_id'] = $connId;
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

            if (! empty($target)) {
                try {
                    SendWhatsAppMessage::dispatch($conversation->business_id, (string) $target, $replyText, [
                        'client_message_id' => $clientMessageId,
                        'to_jid' => (string) $target,
                        'connection_id' => $connId,
                    ]);
                } catch (\Throwable $e) {
                    Log::error("ProcessConversationMessage: WhatsApp dispatch failed for conversation {$conversation->id}: {$e->getMessage()}");
                    $aiMessage->update([
                        'status' => 'failed',
                        'metadata' => array_merge($metadata, ['failure_reason' => 'dispatch_exception']),
                    ]);
                }
            } else {
                Log::warning("ProcessConversationMessage: No recipient target found for conversation {$conversation->id}; deterministic message cannot be dispatched.");
                $aiMessage->update([
                    'status' => 'failed',
                    'metadata' => array_merge($metadata, ['failure_reason' => 'missing_recipient_target']),
                ]);
            }
        }
    }

    private function deferTurn(?int $expectedSequence = null): void
    {
        // A worker can die after claiming turn N, leaving later jobs unable to
        // make progress after the durable lease expires. When a later job sees
        // that gap, put the oldest missing turn back on the queue as well. The
        // claim token fences any duplicate recovery dispatches.
        if ($expectedSequence !== null) {
            $currentSequence = Message::query()->whereKey($this->messageId)->value('turn_sequence');
            if ($currentSequence !== null && $expectedSequence < (int) $currentSequence) {
                $missingMessageId = Message::query()
                    ->where('conversation_id', $this->conversationId)
                    ->where('direction', 'inbound')
                    ->where('turn_sequence', $expectedSequence)
                    ->value('id');

                if ($missingMessageId !== null) {
                    static::dispatch($this->conversationId, (string) $missingMessageId);
                }
            }
        }

        static::dispatch($this->conversationId, $this->messageId, $this->deferCount + 1)
            ->delay(now()->addSeconds(5));
    }

    /**
     * Claim only the next durable inbound turn. Legacy messages without a
     * sequence retain their previous behavior until the history migration path
     * can safely classify them.
     *
     * @return array{state: string, sequence?: int, token?: string}|null
     */
    private function claimInboundTurn(Conversation $conversation, Message $message): ?array
    {
        if ($message->direction !== 'inbound' || $message->turn_sequence === null) {
            return null;
        }

        return DB::transaction(function () use ($conversation, $message): array {
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $sequence = (int) $message->turn_sequence;
            $lastProcessed = (int) $locked->last_processed_inbound_sequence;

            if ($sequence <= $lastProcessed) {
                return ['state' => 'already_processed'];
            }

            if ($sequence !== $lastProcessed + 1) {
                $expectedSequence = $lastProcessed + 1;

                if ($this->deferCount >= self::MAX_DEFER_COUNT) {
                    Log::warning("ProcessConversationMessage: stalled sequence detected after {$this->deferCount} deferrals. Skipping sequence {$expectedSequence} to unblock turn {$sequence} for conversation {$conversation->id}.", [
                        'conversation_id' => $conversation->id,
                        'stalled_sequence' => $expectedSequence,
                        'current_sequence' => $sequence,
                    ]);

                    $stalledTurns = $locked->metadata['stalled_turns'] ?? [];
                    $stalledTurns[] = [
                        'sequence' => $expectedSequence,
                        'skipped_at' => now()->toIso8601String(),
                        'reason' => 'max_deferrals_exceeded',
                        'unblocked_by_sequence' => $sequence,
                    ];
                    $locked->metadata = array_merge($locked->metadata ?? [], ['stalled_turns' => $stalledTurns]);
                    $locked->last_processed_inbound_sequence = $expectedSequence;
                    $locked->processing_inbound_sequence = null;
                    $locked->inbound_turn_claim_token = null;
                    $locked->inbound_turn_lease_until = null;
                    $locked->save();

                    if ($sequence === $expectedSequence + 1) {
                        $token = (string) Str::uuid();
                        $locked->update([
                            'processing_inbound_sequence' => $sequence,
                            'inbound_turn_claim_token' => $token,
                            'inbound_turn_lease_until' => now()->addSeconds(self::TURN_LEASE_SECONDS),
                        ]);

                        return ['state' => 'claimed', 'sequence' => $sequence, 'token' => $token];
                    }

                    return ['state' => 'defer', 'expected_sequence' => $expectedSequence + 1];
                }

                return ['state' => 'defer', 'expected_sequence' => $expectedSequence];
            }

            if ($locked->processing_inbound_sequence === $sequence && $locked->inbound_turn_lease_until?->isFuture()) {
                return ['state' => 'defer'];
            }

            $token = (string) Str::uuid();
            $locked->update([
                'processing_inbound_sequence' => $sequence,
                'inbound_turn_claim_token' => $token,
                'inbound_turn_lease_until' => now()->addSeconds(self::TURN_LEASE_SECONDS),
            ]);

            return ['state' => 'claimed', 'sequence' => $sequence, 'token' => $token];
        });
    }

    /** @param array{state: string, sequence?: int, token?: string}|null $claim */
    private function completeInboundTurnClaim(?array $claim): void
    {
        if (($claim['state'] ?? null) !== 'claimed') {
            return;
        }

        Conversation::query()
            ->whereKey($this->conversationId)
            ->where('processing_inbound_sequence', $claim['sequence'])
            ->where('inbound_turn_claim_token', $claim['token'])
            ->update([
                'last_processed_inbound_sequence' => $claim['sequence'],
                'processing_inbound_sequence' => null,
                'inbound_turn_claim_token' => null,
                'inbound_turn_lease_until' => null,
            ]);
    }

    /** @param array{state: string, sequence?: int, token?: string}|null $claim */
    private function releaseInboundTurnClaim(?array $claim): void
    {
        if (($claim['state'] ?? null) !== 'claimed') {
            return;
        }

        Conversation::query()
            ->whereKey($this->conversationId)
            ->where('processing_inbound_sequence', $claim['sequence'])
            ->where('inbound_turn_claim_token', $claim['token'])
            ->update([
                'processing_inbound_sequence' => null,
                'inbound_turn_claim_token' => null,
                'inbound_turn_lease_until' => null,
            ]);
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error("ProcessConversationMessage permanently failed for message {$this->messageId} in conversation {$this->conversationId}", [
            'exception' => $exception?->getMessage(),
        ]);

        try {
            DB::transaction(function () use ($exception) {
                $conversation = Conversation::whereKey($this->conversationId)->lockForUpdate()->first();
                $message = Message::find($this->messageId);
                if ($conversation && $message && $message->turn_sequence !== null) {
                    $seq = (int) $message->turn_sequence;
                    if ($seq > (int) $conversation->last_processed_inbound_sequence) {
                        $failedTurns = $conversation->metadata['failed_turns'] ?? [];
                        $failedTurns[] = [
                            'sequence' => $seq,
                            'message_id' => $message->id,
                            'failed_at' => now()->toIso8601String(),
                            'error' => $exception?->getMessage(),
                        ];
                        $conversation->metadata = array_merge($conversation->metadata ?? [], ['failed_turns' => $failedTurns]);
                        $conversation->last_processed_inbound_sequence = $seq;
                        $conversation->processing_inbound_sequence = null;
                        $conversation->inbound_turn_claim_token = null;
                        $conversation->inbound_turn_lease_until = null;
                        $conversation->save();
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::error('Failed to cleanup stalled turn state in ProcessConversationMessage::failed: ' . $e->getMessage());
        }
    }

    private function isStaleTurn(Conversation $conversation, Message $message): bool
    {
        if ($message->turn_sequence !== null) {
            return (int) Conversation::query()
                ->whereKey($conversation->id)
                ->value('last_processed_inbound_sequence') >= (int) $message->turn_sequence;
        }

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
