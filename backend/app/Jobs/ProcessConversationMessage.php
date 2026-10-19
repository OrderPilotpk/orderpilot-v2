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
use App\Domain\AI\Tools\BrowseCatalogTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Domain\Chatbot\Services\ConversationTurnClaimManager;
use App\Domain\Chatbot\Services\ConversationTurnPreflightValidator;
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
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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

            // Preflight eligibility checks (F14 refactored)
            $preflightValidator = app(ConversationTurnPreflightValidator::class);
            $preflight = $preflightValidator->validate($conversation, $message);
            if ($preflight->shouldSkip()) {
                return;
            }
            if ($preflight->isAlertAndFallback()) {
                $this->sendDeterministicReply($conversation, $preflight->fallbackReply, $preflight->metadata);

                return;
            }

            $connection = $preflight->connection;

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
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);

                return;
            }

            $trimmedContent = trim((string) $message->content);

            // All deterministic transactional interceptors below must operate on
            // the current session only.  Previously this boundary was reached
            // later inside NativeChatbotEngine, allowing an old proposal or
            // checkout snapshot to be consumed before the 24-hour rollover.
            $sessionManager->ensureActiveSession($conversation, $message);
            $conversation->refresh();
            $conversation->loadMissing(['business', 'customer']);

            if ($this->isGreetingOnly($message, $trimmedContent)) {
                $grounder = app(CustomerChoiceGrounder::class);
                $isAlreadyGreeted = $grounder->isAlreadyGreeted($conversation);
                $grounder->recordGreeting($conversation);

                if ($isAlreadyGreeted) {
                    $replyText = 'Ji kahiye, main aap ki kya madad kar sakta hoon?';
                } else {
                    $englishGreeting = (bool) preg_match('/^\s*(?:hello|hi|hey)\s*[!.,?]*\s*$/iu', $trimmedContent);
                    $replyText = ($englishGreeting ? 'Hello! ' : 'Walaikum Assalam! ')
                        .($conversation->business?->name ?? 'Restaurant').' se khidmat mein hazir hain. Kya mangwana chahenge?';
                }

                $this->sendDeterministicReply($conversation, $replyText, [
                    'intent' => 'greeting',
                    'is_deterministic' => true,
                    'is_repeated_greeting' => $isAlreadyGreeted,
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);

                return;
            }

            // A menu request must produce real WhatsApp media, not an LLM-generated
            // storage URL.  This also makes a new menu request work after Clear.
            if ($this->isExplicitMenuRequest($message, $trimmedContent)) {
                $catalog = app(BrowseCatalogTool::class)->execute([], [
                    'business_id' => (string) $conversation->business_id,
                ]);
                $flyers = $catalog['flyer_images'] ?? [];

                if (! empty($flyers)) {
                    $this->sendDeterministicReply($conversation, 'Yeh raha hamara menu! 📜 Kya main aap ke liye kuch order note karoon?', [
                        'intent' => 'menu_request',
                        'is_deterministic' => true,
                        'source_message_id' => (string) $message->id,
                        'reply_to_message_id' => (string) $message->id,
                    ]);
                    $this->dispatchFlyerMedia($conversation, $flyers, (string) $message->id);

                    return;
                }
            }

            $this->captureExplicitCustomerName($conversation, $message, $trimmedContent);
            $cart = Cart::where('business_id', $conversation->business_id)
                ->where('conversation_id', $conversation->id)
                ->where('status', 'active')
                ->with(['items', 'customer'])
                ->first();

            $grounder = app(CustomerChoiceGrounder::class);
            $addressGrounder = app(DeliveryAddressGrounder::class);
            $confirmationGuard = app(OrderConfirmationGuard::class);

            // A business-authored FAQ is already a grounded answer. Return it
            // directly for a clearly informational turn so an LLM cannot ignore
            // it or replace it with general-world knowledge. Operational facts
            // stay on their structured tool paths because they must be live.
            // A pending cart choice always wins over FAQ retrieval.  For example,
            // "Cheesy Loaded Fries" is a valid FAQ phrase but, after the bot
            // asked which fries the customer wants, it is a cart selection.
            $hasActiveClarification = $grounder->peekPendingClarification($conversation) !== null;
            $faqAnswer = $hasActiveClarification ? null : $this->groundedFaqAnswer($conversation, $trimmedContent);
            if ($faqAnswer !== null) {
                $this->sendDeterministicReply($conversation, $faqAnswer['answer'], [
                    'intent' => 'knowledge_faq',
                    'is_deterministic' => true,
                    'knowledge_faq_id' => $faqAnswer['id'],
                    'knowledge_score' => $faqAnswer['score'],
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);

                return;
            }

            // 4.1 Deterministic Final-Confirmation Interceptor
            $pendingConfirmation = $confirmationGuard->getPending($conversation);
            $activeClarification = $grounder->peekPendingClarification($conversation);
            if ($pendingConfirmation && ($pendingConfirmation['state'] ?? '') === OrderConfirmationGuard::STATE_AWAITING && (! $activeClarification || empty($activeClarification['is_valid']))) {
                if ($confirmationGuard->isExplicitRejection($trimmedContent)) {
                    $confirmationGuard->clear($conversation);
                    $replyText = 'Aap ka order confirm nahi kiya gaya. Aap ki cart mehfooz hai, aap items edit ya naya order place kar sakte hain.';
                    $this->sendDeterministicReply($conversation, $replyText, [
                        'intent' => 'order_confirmation_rejected',
                        'is_deterministic' => true,
                        'source_message_id' => (string) $message->id,
                        'reply_to_message_id' => (string) $message->id,
                    ]);

                    return;
                }

                if ($confirmationGuard->isExplicitFinalConfirmation($trimmedContent)) {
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
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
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
            if (preg_match('/(?:^|\b)(?:cart|basket)\s*(?:dikha|bata|show|check|dekhna|dikhayein|me\s*(?:kya|kia|what)|mein\s*(?:kya|kia|what))|(?:total|bill)\s*(?:dikha|bata|show|check)/iu', $trimmedContent)) {
                $cartTool = app(GetCartTool::class);
                $cartResult = $cartTool->execute([], [
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                ]);
                if (! empty($cartResult['is_empty'])) {
                    $replyText = 'Aap ki cart abhi khali hai.';
                } else {
                    $itemsText = collect($cartResult['items'] ?? [])->map(function ($item) {
                        $name = $item['name'] ?? 'Item';
                        $variant = ! empty($item['variant']) ? " ({$item['variant']})" : '';
                        $qty = (int) ($item['quantity'] ?? 1);
                        $unitPrice = (float) ($item['unit_price'] ?? 0);
                        $lineTotal = (float) ($item['line_total'] ?? 0);
                        $line = "{$qty}x {$name}{$variant} @ Rs ".number_format($unitPrice, 0).' = Rs '.number_format($lineTotal, 0);

                        if (! empty($item['add_ons']) && is_array($item['add_ons'])) {
                            foreach ($item['add_ons'] as $addOn) {
                                $line .= "\n   + ".(is_string($addOn) ? $addOn : ($addOn['name'] ?? 'Add-on'));
                            }
                        }

                        return $line;
                    })->implode("\n");

                    $subtotal = (float) ($cartResult['subtotal'] ?? 0);
                    $deliveryFee = $cartResult['delivery_fee'] !== null ? (float) $cartResult['delivery_fee'] : null;
                    $total = (float) ($cartResult['total'] ?? $subtotal);

                    $replyText = "Aap ki cart:\n{$itemsText}\n\nSubtotal: Rs ".number_format($subtotal, 0);
                    if ($deliveryFee !== null) {
                        $replyText .= "\nDelivery Fee: Rs ".number_format($deliveryFee, 0);
                    }
                    $replyText .= "\nTotal: Rs ".number_format($total, 0).'.';
                }

                if ($this->isStaleTurn($conversation, $message)) {
                    Log::info("ProcessConversationMessage: Suppressing stale deterministic cart read reply for conversation {$conversation->id}.");

                    return;
                }

                $this->sendDeterministicReply($conversation, $replyText, [
                    'intent' => 'cart_read',
                    'is_deterministic' => true,
                    'cart_version' => $cartResult['version'] ?? 0,
                    'total' => (float) ($cartResult['total'] ?? 0),
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);

                return;
            }

            // An address is neither a menu request nor a cart mutation. Persist
            // it through its dedicated tool and tell the customer the one real
            // next checkout step, instead of letting the model turn it into an
            // item-add failure.
            if ($cart && $cart->items->isNotEmpty() && $this->looksLikeDeliveryAddress($trimmedContent)) {
                $addressResult = app(SetDeliveryAddressTool::class)->execute([
                    'delivery_address' => $trimmedContent,
                ], [
                    'business_id' => (string) $conversation->business_id,
                    'conversation_id' => (string) $conversation->id,
                    'incoming_message_id' => (string) $message->id,
                    'incoming_text' => $message->content,
                ]);

                if (! empty($addressResult['success'])) {
                    $this->sendDeterministicReply($conversation, 'Aap ka delivery address save ho gaya hai. Delivery order ke liye payment method bata dein, misal ke taur par Cash on Delivery.', [
                        'intent' => 'delivery_address_saved',
                        'is_deterministic' => true,
                        'source_message_id' => (string) $message->id,
                        'reply_to_message_id' => (string) $message->id,
                    ]);

                    return;
                }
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
                        'incoming_message_id' => (string) $message->id,
                        'trusted_programmatic_context' => true,
                    ]);

                    if (! empty($mutation['success'])) {
                        $grounder->clearPendingClarification($conversation);

                        $convFresh = $conversation->fresh();
                        $meta = $convFresh->metadata ?? [];
                        if (isset($meta['pending_order_confirmation'])) {
                            $meta['pending_order_confirmation']['state'] = 'stale';
                            $convFresh->update(['metadata' => $meta]);
                            $conversation->metadata = $meta;
                        }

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
                            $remainingIntents = [];
                            $unresolvedAmbiguous = null;

                            foreach ($planIntents as $intent) {
                                if (($intent['state'] ?? '') === 'ambiguous') {
                                    $remainingIntents[] = $intent;
                                    if ($unresolvedAmbiguous === null) {
                                        $unresolvedAmbiguous = $intent;
                                    }
                                    continue;
                                }

                                // A single customer turn can contain more than one item
                                // needing a variant. Keep every *other* unresolved variant
                                // in the durable plan; the next one is promoted below.
                                if (($intent['state'] ?? '') === 'awaiting_variant' || ! empty($intent['requires_variant'])) {
                                    if ((string) ($intent['menu_item_id'] ?? '') !== (string) $pendingItem->id) {
                                        $remainingIntents[] = $intent;
                                    }
                                    continue;
                                }

                                if (($intent['state'] ?? '') !== 'pending') {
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
                                        $autoAddedNames[] = ($siblingQuantity > 1 ? "{$siblingQuantity}x " : '').$siblingName;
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
                            if (! empty($remainingIntents)) {
                                $metadata['pending_order_plan'] = [
                                    'created_at' => $plan['created_at'] ?? now()->toIso8601String(),
                                    'intents' => $remainingIntents,
                                ];
                            } else {
                                unset($metadata['pending_order_plan']);
                            }
                            $freshConversation->metadata = $metadata;
                            $freshConversation->save();
                            $conversation->metadata = $metadata;

                            if ($unresolvedAmbiguous !== null) {
                                $candidateItems = $unresolvedAmbiguous['candidate_items'] ?? [];
                                $candidateIds = array_column($candidateItems, 'id');
                                $candidateModels = MenuItem::where('business_id', $conversation->business_id)
                                    ->whereIn('id', $candidateIds)
                                    ->get();
                                $grounder->storePendingItemClarification(
                                    $conversation,
                                    $candidateModels,
                                    (int) ($unresolvedAmbiguous['quantity'] ?? 1)
                                );
                            } else {
                                $nextVariantIntent = collect($remainingIntents)->first(
                                    fn ($intent) => ($intent['state'] ?? '') === 'awaiting_variant'
                                        || ! empty($intent['requires_variant'])
                                );
                                if (is_array($nextVariantIntent) && Str::isUuid((string) ($nextVariantIntent['menu_item_id'] ?? ''))) {
                                    $nextVariantItem = MenuItem::where('business_id', $conversation->business_id)
                                        ->whereKey($nextVariantIntent['menu_item_id'])
                                        ->where('is_available', true)
                                        ->with('variants')
                                        ->first();
                                    if ($nextVariantItem) {
                                        $grounder->storePendingVariantClarification(
                                            $conversation,
                                            $nextVariantItem,
                                            max(1, (int) ($nextVariantIntent['quantity'] ?? 1))
                                        );
                                    }
                                }
                            }
                        }

                        $addedQty = (int) ($pendingVariant['quantity'] ?? 1);
                        $qtyPrefix = $addedQty > 1 ? "{$addedQty}x " : '';
                        $itemName = $mutation['added_item']['name'] ?? $pendingItem->name;
                        $variantName = $mutation['added_item']['variant'] ?? $resolvedVariant['variant']->name;
                        $firstAddedText = "{$qtyPrefix}{$itemName} ({$variantName})";
                        $allAdded = array_merge([$firstAddedText], $autoAddedNames);
                        $addedListText = implode(', ', $allAdded);
                        $totalFormatted = number_format((float) ($receiptMutation['total'] ?? 0), 0);

                        $ambiguousPrompt = '';
                        if (isset($unresolvedAmbiguous) && $unresolvedAmbiguous !== null) {
                            $candNames = collect($unresolvedAmbiguous['candidate_items'] ?? [])->pluck('name')->implode(' ya ');
                            $ambiguousPrompt = " Barah-e-karam {$unresolvedAmbiguous['item_name']} ke liye batayein: {$candNames} mein se kaun sa item?";
                        } elseif (isset($nextVariantItem) && $nextVariantItem) {
                            $variantNames = $nextVariantItem->variants
                                ->filter(fn ($variant) => $variant->is_available !== false)
                                ->pluck('name')
                                ->implode(' ya ');
                            $ambiguousPrompt = " Barah-e-karam {$nextVariantItem->name} ka size/variant batayein: {$variantNames}.";
                        }

                        $replyText = "{$addedListText} cart mein add kar diye hain. Total: Rs {$totalFormatted}.{$ambiguousPrompt}";
                        $validation = app(CatalogFactualValidator::class)->validate($replyText, $trimmedContent, [
                            'business_id' => (string) $conversation->business_id,
                            'conversation_id' => (string) $conversation->id,
                        ], array_reverse($mutationTraces));
                        $this->sendDeterministicReply($conversation, $validation['reply'], [
                            'intent' => 'variant_clarification_resolved',
                            'is_deterministic' => true,
                            'factual_validation_status' => $validation['status'],
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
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

            // 4.3b Item Selection Interceptor: resolve an active ambiguous menu-item choice
            // deterministically, preserving the quantity carried by the pending clarification.
            // Reload the persisted state here.  A selection arrives in a later
            // queued job, so relying on the conversation instance captured at
            // job start can bypass this authoritative clarification path.
            $selectionConversation = $conversation->fresh(['business', 'customer']);
            $pendingItemSelection = $selectionConversation
                ? $grounder->peekPendingClarification($selectionConversation)
                : null;
            if (($pendingItemSelection['type'] ?? null) === 'item_selection' && ($pendingItemSelection['_validity'] ?? null) === 'active') {
                $resolvedItem = $grounder->resolveGroundedMenuItem(
                    (string) $selectionConversation->business_id,
                    null,
                    $trimmedContent,
                    $selectionConversation
                );

                if (($resolvedItem['status'] ?? null) === 'resolved' && ! empty($resolvedItem['item'])) {
                    $selectedItem = $resolvedItem['item'];
                    $selectedQuantity = max(1, (int) ($resolvedItem['quantity'] ?? $pendingItemSelection['quantity'] ?? 1));
                    $mutation = app(AddToCartTool::class)->execute([
                        'item_id' => (string) $selectedItem->id,
                        'quantity' => $selectedQuantity,
                    ], [
                        'business_id' => $selectionConversation->business_id,
                        'conversation_id' => $selectionConversation->id,
                        'incoming_text' => $message->content,
                        'incoming_message_id' => (string) $message->id,
                        'trusted_programmatic_context' => true,
                    ]);

                    if (! empty($mutation['success'])) {
                        $grounder->clearPendingClarification($conversation);
                        $freshConversation = $conversation->fresh();
                        $metadata = $freshConversation->metadata ?? [];
                        $plan = $metadata['pending_order_plan'] ?? null;
                        $createdAt = is_array($plan) && ! empty($plan['created_at']) ? Carbon::parse($plan['created_at']) : null;
                        $activePlan = $createdAt?->greaterThanOrEqualTo(now()->subMinutes(CustomerChoiceGrounder::PENDING_CLARIFICATION_TTL_MINUTES)) ?? false;
                        $additionalNames = [];
                        $receiptMutation = $mutation;

                        // Complete only the already-grounded sibling intents once the
                        // customer resolves the ambiguous item.  This is trusted
                        // programmatic execution of the original customer sentence.
                        if ($activePlan) {
                            $remainingIntents = [];
                            foreach ($plan['intents'] ?? [] as $intent) {
                                if (in_array($intent['state'] ?? '', ['awaiting_variant', 'ambiguous'], true) || ! empty($intent['requires_variant'])) {
                                    $remainingIntents[] = $intent;
                                    continue;
                                }
                                if (($intent['state'] ?? '') !== 'pending') {
                                    continue;
                                }
                                $siblingId = (string) ($intent['menu_item_id'] ?? '');
                                $siblingQty = max(1, (int) ($intent['quantity'] ?? 1));
                                $sibling = Str::isUuid($siblingId)
                                    ? MenuItem::where('business_id', $conversation->business_id)->whereKey($siblingId)->where('is_available', true)->first()
                                    : null;
                                if (! $sibling) {
                                    continue;
                                }
                                $siblingMutation = app(AddToCartTool::class)->execute([
                                    'item_id' => (string) $sibling->id,
                                    'quantity' => $siblingQty,
                                ], [
                                    'business_id' => $conversation->business_id,
                                    'conversation_id' => $conversation->id,
                                    'trusted_programmatic_context' => true,
                                ]);
                                if (! empty($siblingMutation['success'])) {
                                    $additionalNames[] = ($siblingQty > 1 ? "{$siblingQty}x " : '').($siblingMutation['added_item']['name'] ?? $sibling->name);
                                    $receiptMutation = $siblingMutation;
                                }
                            }
                            if ($remainingIntents !== []) {
                                $metadata['pending_order_plan'] = [
                                    'created_at' => $plan['created_at'] ?? now()->toIso8601String(),
                                    'intents' => $remainingIntents,
                                ];
                            } else {
                                unset($metadata['pending_order_plan']);
                            }
                        }
                        $freshConversation->update(['metadata' => $metadata]);
                        $conversation->metadata = $metadata;

                        // Continue a multi-item request deterministically: after an
                        // ambiguous item is selected, ask only for the next unresolved
                        // variant instead of handing the sentence back to the LLM.
                        $nextVariantItem = null;
                        if ($activePlan && $remainingIntents !== []) {
                            $nextVariantIntent = collect($remainingIntents)->first(
                                fn ($intent) => ($intent['state'] ?? '') === 'awaiting_variant'
                                    || ! empty($intent['requires_variant'])
                            );
                            if (is_array($nextVariantIntent) && Str::isUuid((string) ($nextVariantIntent['menu_item_id'] ?? ''))) {
                                $nextVariantItem = MenuItem::where('business_id', $conversation->business_id)
                                    ->whereKey($nextVariantIntent['menu_item_id'])
                                    ->where('is_available', true)
                                    ->with('variants')
                                    ->first();
                                if ($nextVariantItem) {
                                    $grounder->storePendingVariantClarification(
                                        $conversation,
                                        $nextVariantItem,
                                        max(1, (int) ($nextVariantIntent['quantity'] ?? 1))
                                    );
                                }
                            }
                        }

                        $replyText = ($selectedQuantity > 1 ? "{$selectedQuantity}x " : '')
                            .($mutation['added_item']['name'] ?? $selectedItem->name)
                            .(empty($additionalNames) ? '' : ', '.implode(', ', $additionalNames))
                            .' cart mein add kar diye hain. Total: Rs '.number_format((float) ($receiptMutation['total'] ?? 0), 0).'.';
                        if ($nextVariantItem) {
                            $variantNames = $nextVariantItem->variants
                                ->filter(fn ($variant) => $variant->is_available !== false)
                                ->pluck('name')
                                ->implode(' ya ');
                            $replyText .= " Barah-e-karam {$nextVariantItem->name} ka size/variant batayein: {$variantNames}.";
                        }
                        $validation = app(CatalogFactualValidator::class)->validate($replyText, $trimmedContent, [
                            'business_id' => (string) $conversation->business_id,
                            'conversation_id' => (string) $conversation->id,
                        ], [['tool' => 'Add_To_Cart', 'result' => $mutation]]);
                        $this->sendDeterministicReply($conversation, $validation['reply'], [
                            'intent' => 'item_clarification_resolved',
                            'is_deterministic' => true,
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
                        ]);

                        return;
                    }
                }
            }

            // 4.4 Item Proposal Interceptor (e.g. Bot proposed item addition; handles "Han kro" or "Nahi")
            $pendingProposal = $grounder->getPendingClarification($conversation);
            if (($pendingProposal['type'] ?? null) === 'item_proposal' && ! empty($pendingProposal['menu_item_id'])) {
                $pendingItem = MenuItem::where('business_id', $conversation->business_id)
                    ->whereKey($pendingProposal['menu_item_id'])
                    ->with('variants')
                    ->first();

                $isAffirmative = $confirmationGuard->isExplicitConfirmation($trimmedContent)
                    || (bool) preg_match('/^(?:han\s*kro|haan\s*kro|han\s*kardo|haan\s*kardo|kar\s*do|kardo|krdo|kr\s*do|shamil\s*kar\s*do|add\s*kar\s*do|add\s*kardo|add\s*krdo|han\s*bhai|haan\s*bhai|yes|han|haan|jee|ji)\b/iu', $trimmedContent);

                $isNegative = $confirmationGuard->isExplicitRejection($trimmedContent)
                    || (bool) preg_match('/^(?:nahi|nahin|nhi|na|no|mat\s*karo|mat\s*kro|rehne\s*do|reh\s*ne\s*do|nahi\s*chahiye|cancel)\b/iu', $trimmedContent);

                if ($isNegative) {
                    $grounder->clearPendingClarification($conversation);
                    $replyText = 'Ji theek hai, item add nahi kiya gaya. Kya aap kuch aur order karna chahenge?';
                    $this->sendDeterministicReply($conversation, $replyText, [
                        'intent' => 'item_proposal_rejected',
                        'is_deterministic' => true,
                        'source_message_id' => (string) $message->id,
                        'reply_to_message_id' => (string) $message->id,
                    ]);

                    return;
                }

                if ($isAffirmative && $pendingItem) {
                    $propQty = (int) ($pendingProposal['quantity'] ?? 1);
                    $propVariantId = ! empty($pendingProposal['variant_id']) ? (string) $pendingProposal['variant_id'] : null;

                    $mutation = app(AddToCartTool::class)->execute([
                        'item_id' => (string) $pendingItem->id,
                        'quantity' => $propQty,
                        'variant_id' => $propVariantId,
                    ], [
                        'business_id' => $conversation->business_id,
                        'conversation_id' => $conversation->id,
                        'incoming_text' => $message->content,
                        'incoming_message_id' => (string) $message->id,
                        'trusted_programmatic_context' => true,
                    ]);

                    if (! empty($mutation['success'])) {
                        $grounder->clearPendingClarification($conversation);

                        $convFresh = $conversation->fresh();
                        $meta = $convFresh->metadata ?? [];
                        if (isset($meta['pending_order_confirmation'])) {
                            $meta['pending_order_confirmation']['state'] = 'stale';
                            $convFresh->update(['metadata' => $meta]);
                            $conversation->metadata = $meta;
                        }

                        $variantName = $pendingProposal['variant_name'] ?? null;
                        if (! $variantName && $propVariantId) {
                            $variantName = $pendingItem->variants->firstWhere('id', $propVariantId)?->name;
                        }

                        $itemDesc = $variantName ? "{$pendingItem->name} ({$variantName})" : $pendingItem->name;
                        $qtyText = $propQty > 1 ? "{$propQty}x " : '';
                        $total = (float) ($mutation['total'] ?? 0);
                        $replyText = "{$qtyText}{$itemDesc} aap ke cart mein add kar diya hai! Total: Rs ".number_format($total, 0).'.';

                        $validation = app(CatalogFactualValidator::class)->validate($replyText, $trimmedContent, [
                            'business_id' => (string) $conversation->business_id,
                            'conversation_id' => (string) $conversation->id,
                        ], [
                            [
                                'tool' => 'Add_To_Cart',
                                'result' => $mutation,
                            ],
                        ]);

                        $this->sendDeterministicReply($conversation, $validation['reply'], [
                            'intent' => 'item_proposal_accepted',
                            'is_deterministic' => true,
                            'factual_validation_status' => $validation['status'],
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
                            'receipt' => [
                                'action' => 'add_to_cart',
                                'item_id' => (string) $pendingItem->id,
                                'variant_id' => $propVariantId,
                                'cart_version' => $mutation['version'] ?? null,
                                'total' => $total,
                            ],
                        ]);

                        return;
                    }
                }

                if (! $isAffirmative && ! $isNegative) {
                    $grounder->clearPendingClarification($conversation);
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
            $hasCartMutation = false;
            if (! empty($result['tool_traces'])) {
                foreach ($result['tool_traces'] as $trace) {
                    $toolName = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                    if (in_array($toolName, ['addtocart', 'adddealtocart', 'updatecartaddons', 'updatequantity', 'removecartitem', 'setdeliveryaddress', 'createorder'], true)) {
                        $hasCartMutation = true;
                    }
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

            // Suppress automatic menu flyer media dispatch during item addition/mutation turns,
            // or when customer did not explicitly ask to see the menu flyer (e.g. asking recommendations/counts).
            $explicitMenuAsked = (bool) preg_match('/\b(?:menu|flyer|catalog|catalogue|rate\s*list|price\s*list)\b/iu', $trimmedContent);
            if ($hasCartMutation || ! $explicitMenuAsked) {
                $flyerImages = [];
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
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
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

            $this->dispatchFlyerMedia($conversation, $flyerImages, (string) $message->id);
            });
            $completedNormally = true;
        } catch (LockTimeoutException $e) {
            // Another worker owns this conversation turn. This is normal under
            // concurrent queue workers, not a customer-visible job failure.
            // Schedule a new queue record for the same durable message rather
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

    private function deferTurn(?int $expectedSequence = null): void
    {
        app(ConversationTurnClaimManager::class)->deferTurn($this->conversationId, $this->messageId, $this->deferCount, $expectedSequence);
    }

    private function dispatchFlyerMedia(Conversation $conversation, array $flyerImages, ?string $sourceMessageId = null): void
    {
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
                        'source_message_id' => $sourceMessageId,
                        'reply_to_message_id' => $sourceMessageId,
                        'flyer_id' => $flyer['id'] ?? null,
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
                                'media_url' => $freshMediaUrl,
                                'media_type' => $logicalMediaType,
                                'mime_type' => $flyer['mime_type'] ?? 'image/jpeg',
                                'original_name' => $flyer['name'] ?? null,
                            ]
                        );
                    }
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

        // Authoritative summary generation entirely from cart and pending checkout snapshot.
        // Never rely on fragile regex correction of arbitrary LLM-generated prices.
        $cartId = $pending['cart_id'] ?? null;
        $cart = $cartId ? Cart::with('items')->find($cartId) : null;

        $itemsSummary = '';
        if ($cart && $cart->items->isNotEmpty()) {
            $itemsLines = [];
            foreach ($cart->items as $item) {
                $variantStr = ! empty($item->variant_name_snapshot) ? " ({$item->variant_name_snapshot})" : '';
                $unitPrice = number_format((float) $item->unit_price, 0);
                $lineTotal = number_format((float) $item->line_total, 0);
                $line = "{$item->quantity}x {$item->item_name_snapshot}{$variantStr} @ Rs {$unitPrice} = Rs {$lineTotal}";

                if (! empty($item->add_ons_snapshot) && is_array($item->add_ons_snapshot)) {
                    foreach ($item->add_ons_snapshot as $addOn) {
                        $aoName = is_array($addOn) ? ($addOn['name'] ?? 'Add-on') : (string) $addOn;
                        $aoPrice = is_array($addOn) && isset($addOn['price']) ? ' (+Rs '.number_format((float) $addOn['price'], 0).')' : '';
                        $line .= "\n   + {$aoName}{$aoPrice}";
                    }
                }
                $itemsLines[] = $line;
            }
            $itemsSummary = implode("\n", $itemsLines)."\n\n";
        }

        $subtotal = number_format((float) ($pending['subtotal'] ?? 0), 0);
        $deliveryFee = number_format((float) ($pending['delivery_fee'] ?? 0), 0);
        $total = number_format((float) ($pending['total'] ?? 0), 0);
        $fulfillment = ($pending['fulfillment_type'] ?? 'delivery') === 'pickup' ? 'Self-Pickup / Counter' : 'Delivery';
        $payment = strtoupper((string) ($pending['payment_method'] ?? 'COD'));

        $replyText = "Order Summary:\n"
            .$itemsSummary
            ."Subtotal: Rs {$subtotal}\n";

        if (($pending['fulfillment_type'] ?? 'delivery') !== 'pickup') {
            $replyText .= "Delivery Fee: Rs {$deliveryFee}\n";
            if (! empty($pending['delivery_address'])) {
                $replyText .= "Delivery Address: {$pending['delivery_address']}\n";
            }
        } else {
            $replyText .= "Fulfillment: {$fulfillment}\n";
        }

        $replyText .= "Payment Method: {$payment}\n"
            ."Total Bill: Rs {$total}\n\n"
            ."Kya main aap ka order confirm kar doon?";

        $clientId = $clientMessageId ?: (string) Str::uuid();
        $metadata = array_merge($extraMetadata, [
            'checkout_summary_snapshot_id' => $snapshotId,
            'is_checkout_summary' => true,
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

        // Outbound deduplication using authoritative inbound event/message IDs and outbound idempotency keys.
        // Preserves distinct legitimate inbound messages even if content matches.
        $sourceMessageId = $metadata['source_message_id'] ?? null;
        if ($sourceMessageId) {
            $alreadyReplied = Message::where('conversation_id', $conversation->id)
                ->where('direction', 'outbound')
                ->where('metadata->source_message_id', (string) $sourceMessageId)
                ->exists();

            if ($alreadyReplied) {
                Log::info("ProcessConversationMessage: Suppressing duplicate deterministic reply for source_message_id {$sourceMessageId}.");

                return;
            }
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

    /**
     * Claim only the next durable inbound turn. Legacy messages without a
     * sequence retain their previous behavior until the history migration path
     * can safely classify them.
     *
     * @return array{state: string, sequence?: int, token?: string}|null
     */
    private function claimInboundTurn(Conversation $conversation, Message $message): ?array
    {
        return app(ConversationTurnClaimManager::class)->claimInboundTurn($conversation, $message, $this->deferCount);
    }

    /** @param array{state: string, sequence?: int, token?: string}|null $claim */
    private function completeInboundTurnClaim(?array $claim): void
    {
        app(ConversationTurnClaimManager::class)->completeInboundTurnClaim($this->conversationId, $claim);
    }

    /** @param array{state: string, sequence?: int, token?: string}|null $claim */
    private function releaseInboundTurnClaim(?array $claim): void
    {
        app(ConversationTurnClaimManager::class)->releaseInboundTurnClaim($this->conversationId, $claim);
    }

    public function failed(?\Throwable $exception): void
    {
        app(ConversationTurnClaimManager::class)->failInboundTurnClaim($this->conversationId, $this->messageId, $exception);
    }

    private function isStaleTurn(Conversation $conversation, Message $message): bool
    {
        return app(ConversationTurnClaimManager::class)->isStaleTurn($conversation, $message);
    }

    /**
     * Return only a high-confidence, business-authored FAQ answer for a
     * non-transactional question.  This deliberately excludes facts that can
     * change during the day, which remain authoritative only through their
     * dedicated structured tools.
     *
     * @return array{id: string, answer: string, score: float}|null
     */
    private function groundedFaqAnswer(Conversation $conversation, string $text): ?array
    {
        if ($text === '' || $this->hasCartMutationIntent($text)) {
            return null;
        }

        if (preg_match('/\b(?:price|rate|cost|kitne|kitnay|timing|hours?|open|close|delivery|fee|charges?|payment|cash|cod|easypaisa|jazzcash|bank)\b/iu', $text)) {
            return null;
        }

        $result = app(FaqSearchService::class)->search((string) $conversation->business_id, $text, 1)[0] ?? null;
        if (! is_array($result) || (float) ($result['score'] ?? 0) < 0.80) {
            return null;
        }

        $content = (string) ($result['content'] ?? '');
        $answer = trim((string) preg_replace('/^Q:\s*.*?\R+A:\s*/su', '', $content));
        if ($answer === '') {
            return null;
        }

        return [
            'id' => (string) ($result['id'] ?? ''),
            'answer' => $answer,
            'score' => (float) $result['score'],
        ];
    }

    /**
     * Persist an explicitly supplied customer name for the current conversation.
     * This deliberately accepts only clear self-identification phrases so ordinary
     * ordering text cannot overwrite the customer record.
     */
    private function captureExplicitCustomerName(Conversation $conversation, Message $message, string $text): void
    {
        if ($message->direction !== 'inbound' || ! in_array($message->sender_type, ['customer', 'client'], true) || ! $conversation->customer) {
            return;
        }

        if (! preg_match('/\b(?:mera\s+naam\s+|my\s+name\s+is\s+|i\s+am\s+)([\p{L}][\p{L}\'\-]{1,40})\b/iu', $text, $matches)) {
            return;
        }

        $name = trim($matches[1]);
        if ($name !== '') {
            $conversation->customer->update(['name' => $name]);
        }
    }

    /**
     * Keep a bare Roman-Urdu greeting deterministic and in the customer's
     * language.  Any greeting that also carries a request remains available to
     * the normal intent/tool path.
     */
    private function isGreetingOnly(Message $message, string $text): bool
    {
        if ($message->direction !== 'inbound' || ! in_array($message->sender_type, ['customer', 'client'], true)) {
            return false;
        }

        return (bool) preg_match('/^\s*(?:ass?alam(?:\s*o\s*alaikum)?|salam|aoa|hello|hi|hey)\s*[!.,?]*\s*$/iu', $text);
    }

    private function isExplicitMenuRequest(Message $message, string $text): bool
    {
        if ($message->direction !== 'inbound' || ! in_array($message->sender_type, ['customer', 'client'], true)) {
            return false;
        }

        if (! preg_match('/\b(?:menu|flyer|catalog|catalogue|rate\s*list|price\s*list)\b/iu', $text)) {
            return false;
        }

        // Do not intercept questions, inquiries, counts, or recommendation requests about the menu.
        // These belong to the AI catalog search tools so the customer gets a meaningful answer.
        if (preg_match('/\b(?:achi|achhi|achha|best|top|famous|special|recommend|kitn[aeio]|how many|which|kons[aei]|kya kya|kya hai|hai kya|kon kon|options)\b/iu', $text)) {
            return false;
        }

        // This shortcut is intentionally browse-only. A mixed request must reach
        // the normal engine, which can both browse and apply the grounded cart
        // mutation. Returning a flyer here would silently discard the order.
        return ! $this->hasCartMutationIntent($text);
    }

    private function hasCartMutationIntent(string $text): bool
    {
        return (bool) preg_match(
            '/\b(?:add|order|buy|include|remove|delete|cancel|checkout|confirm|place\s+(?:an?\s+)?order|kr\s*do|kar\s*do|lag[aā]\s*do|hata\s*do|nikal\s*do|mangw[aā]\s*do)\b|\b\d+\s*(?:x\b|[\p{L}])/iu',
            $text
        );
    }

    private function looksLikeDeliveryAddress(string $text): bool
    {
        return (bool) preg_match(
            '/\b(?:house|home|flat|apartment|apt\.?|street|st\.?|road|rd\.?|lane|block|sector|unit|phase|near|mohalla|gali|latifabad|gulshan|city|town)\b|\b\d{1,5}\s*\/\s*[a-z]\b/iu',
            $text
        );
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
