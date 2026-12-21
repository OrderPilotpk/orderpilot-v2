<?php

namespace App\Jobs;

use App\Domain\Agent\BusinessIncidentService;
use App\Domain\Agent\ConversationLanguage;
use App\Domain\Agent\Integration\AgentKernelConversationHandler;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Integration\AgentUsageLimits;
use App\Domain\Agent\Integration\AiDailyRunQuota;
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
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AgentTransaction;
use App\Models\AiRun;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\WhatsAppConnection;
use App\Services\BusinessOperatingHoursService;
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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ProcessConversationMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * A turn can call the model several times, so it gets more time than the worker default but always
     * less than the queue's retry_after (see config/queue.php), and a timed-out turn is failed, not re-run:
     * running it again could repeat cart changes. Waiting for the conversation lock may be retried;
     * the first real exception fails the job and failed() tells the customer.
     */
    public int $timeout = 150;

    public bool $failOnTimeout = true;

    public int $tries = 3;

    public int $maxExceptions = 1;

    public function __construct(
        public string $conversationId,
        public string $messageId
    ) {}

    public function handle(ChatbotEngine $engine): void
    {
        try {
            $this->handleLocked($engine);
        } catch (LockTimeoutException) {
            // Another turn for this conversation is still running: try again shortly instead of failing this message.
            Log::info("ProcessConversationMessage: conversation {$this->conversationId} is busy; message {$this->messageId} will be retried.");
            $this->release(10);
        }
    }

    /**
     * Runs when the job has failed for good (timeout, exception, attempts used up). The customer must
     * never be left in silence: unless a reply already exists for this message, send the fallback and
     * flag the conversation so the restaurant sees it.
     */
    public function failed(Throwable $e): void
    {
        Log::error('ProcessConversationMessage failed', [
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'error' => class_basename($e).': '.SensitiveDataRedactor::redact($e->getMessage()),
        ]);

        $conversation = Conversation::find($this->conversationId);
        if (! $conversation) {
            return;
        }

        AiRun::where('conversation_id', $conversation->id)->where('message_id', $this->messageId)->where('status', 'running')->update(['status' => 'failed']);

        // The owner of the platform hears about it (SuperAdmin > Business Issues + email); the restaurant does not.
        app(BusinessIncidentService::class)->record(
            (string) $conversation->business_id,
            BusinessIncidentService::KIND_JOB_FAILED,
            class_basename($e).': '.SensitiveDataRedactor::redact($e->getMessage()),
            (string) $conversation->id,
        );

        $alreadyAnswered = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereIn('sender_type', ['ai', 'agent'])
            ->where(fn ($q) => $q->where('metadata->source_message_id', $this->messageId)->orWhere('metadata->reply_to_message_id', $this->messageId))
            ->exists();

        $conversation->update(['ai_status' => 'needs_attention']);
        if ($alreadyAnswered) {
            return;
        }

        $this->sendDeterministicReply($conversation, (string) Config::get('agent.kernel.fallback_reply'), [
            'error_type' => 'job_failed',
            'source_message_id' => $this->messageId,
            'reply_to_message_id' => $this->messageId,
            'is_deterministic' => true,
        ]);
    }

    /** "typing…" and a read receipt for a real Meta Cloud or QR-linked (Baileys) chat; never for test chats, or when switched off. */
    private function showTyping(Conversation $conversation, Message $message): void
    {
        if (! (bool) Config::get('services.meta.typing_indicator', true) || $conversation->isTest() || empty($message->whatsapp_message_id)) {
            Log::info('Typing indicator skipped', [
                'switched_off' => ! (bool) Config::get('services.meta.typing_indicator', true),
                'test_chat' => $conversation->isTest(),
                'has_whatsapp_message_id' => ! empty($message->whatsapp_message_id),
            ]);

            return;
        }

        try {
            $connections = WhatsAppConnection::where('business_id', $conversation->business_id)->limit(2)->get();
            $connection = $connections->count() === 1 ? $connections->first() : null;
            if ($connection !== null && $connection->isMetaCloud()) {
                app(MetaCloudGateway::class)->showTyping($connection, (string) $message->whatsapp_message_id);
            } elseif ($connection !== null && $connection->transport === 'baileys') {
                // The QR-linked number: read receipt (blue ticks) and "typing..." through the gateway.
                app(\App\Domain\WhatsApp\Services\BaileysWhatsAppGateway::class)->showTyping($connection, (string) $message->whatsapp_message_id);
            } else {
                Log::info('Typing indicator not applicable', ['conversation_id' => (string) $conversation->id, 'connections' => $connections->count(), 'transport' => $connection?->transport]);
            }
        } catch (Throwable $e) {
            Log::info('Typing indicator skipped', ['error' => class_basename($e)]);
        }
    }

    private function handleLocked(ChatbotEngine $engine): void
    {
        $lockKey = "lock:conversation:{$this->conversationId}";

        // Use atomic lock to serialize messages per conversation
        Cache::lock($lockKey, (int) Config::get('queue.conversation_lock.ttl', 170))->block((int) Config::get('queue.conversation_lock.wait', 30), function () use ($engine) {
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
                Log::warning("ProcessConversationMessage: Business {$conversation->business_id} has AI disabled/unconfigured. Setting needs_attention and sending fallback.");
                $conversation->update(['ai_status' => 'needs_attention']);
                app(BusinessIncidentService::class)->record((string) $conversation->business_id, BusinessIncidentService::KIND_AI_DISABLED, 'AI is disabled or not configured for this business.', (string) $conversation->id);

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
                        'content' => '⚠️ SYSTEM ALERT: The assistant is switched off or not set up for this business. Our team has been notified.',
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

            // A worker that died mid-turn leaves its run 'running'. If that turn already changed the order
            // draft, running the turn again could add the same items twice: hand the chat to staff instead.
            if ($this->previousAttemptChangedTheOrder($conversation, $message)) {
                return;
            }

            // Optional owner setting: outside opening hours the bot stays quiet and sends one closed notice.
            if ($this->answerWithClosedNotice($conversation, $message)) {
                return;
            }

            // Cost guards: too many messages from one chat, or the business used up its daily bot budget.
            if ($this->answerWithLimitNotice($conversation, $message)) {
                return;
            }

            // The bot will answer: show "typing…" to the customer while it works.
            $this->showTyping($conversation, $message);

            // Agent kernel: owns pinned test conversations, and real Meta Cloud conversations
            // assigned by the staging pilot (flag-gated, off by default, never in production).
            // Runs after the lock, block, takeover, AI-enabled and duplicate checks above.
            AgentKernelRouting::assignPilot($conversation, AgentKernelRouting::pilotConnection($conversation), $message);
            AgentKernelRouting::assignRollout($conversation, AgentKernelRouting::rolloutConnection($conversation), $message);
            if (AgentKernelRouting::handles($conversation)) {
                app(AgentKernelConversationHandler::class)->handle($conversation, $message);

                return;
            }
            if (AgentKernelRouting::isSuspended($conversation)) {
                // Kernel-owned conversation while the kernel is off: never switch architectures mid-conversation.
                $conversation->update(['ai_status' => 'needs_attention']);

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

                // The reset left nothing in progress: a conversation the kernel would cover moves to it here.
                AgentKernelRouting::assignPilot($conversation, AgentKernelRouting::pilotConnection($conversation));
                AgentKernelRouting::assignRollout($conversation, AgentKernelRouting::rolloutConnection($conversation));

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
                $cutoff = now()->subHours(48);

                // 1. Prefer current conversation order
                $pendingOrder = BusinessPaymentMethodService::whereReceiptMethod(RestaurantOrder::where('business_id', $conversation->business_id))
                    ->where('conversation_id', $conversation->id)
                    ->whereIn('payment_status', ['awaiting_receipt', 'rejected', 'pending'])
                    ->where('status', '!=', 'cancelled')
                    ->where('created_at', '>=', $cutoff)
                    ->latest()
                    ->first();

                // 2. Fallback to customer's unique eligible order
                if (! $pendingOrder && ! $conversation->isTest() && $conversation->customer_id) {
                    $eligibleOrders = BusinessPaymentMethodService::whereReceiptMethod(RestaurantOrder::where('business_id', $conversation->business_id))
                        ->where('customer_id', $conversation->customer_id)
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

                    // The customer must not be left in silence, and the platform owner must hear about it. A retry of
                    // this job (the message already has a reply) neither answers nor records again.
                    $alreadyAnswered = Message::where('conversation_id', $conversation->id)
                        ->where('direction', 'outbound')
                        ->whereIn('sender_type', ['ai', 'agent'])
                        ->where(fn ($q) => $q->where('metadata->source_message_id', (string) $message->id)->orWhere('metadata->reply_to_message_id', (string) $message->id))
                        ->exists();
                    if (! $alreadyAnswered) {
                        $haltCode = (string) $result['error_code'];
                        app(BusinessIncidentService::class)->record(
                            (string) $conversation->business_id,
                            in_array($haltCode, [AiMeteringUnavailableException::ERROR_CODE, AiProviderAttemptFinalizationException::ERROR_CODE], true)
                                ? BusinessIncidentService::KIND_AI_ERROR
                                : BusinessIncidentService::KIND_AI_DISABLED,
                            'AI runtime halted: '.$haltCode,
                            (string) $conversation->id,
                        );

                        $this->sendDeterministicReply($conversation, 'Maazrat, thora technical issue aaya hai. Barah-e-karam dobara try karein. 🙏', [
                            'error_type' => 'ai_runtime_unavailable',
                            'error_code' => $haltCode,
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
                            'is_deterministic' => true,
                        ]);
                    }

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

                // The technical reason goes to the platform owner (SuperAdmin > Business Issues + email), never to the restaurant.
                app(BusinessIncidentService::class)->record(
                    (string) $conversation->business_id,
                    $isQuotaError ? BusinessIncidentService::KIND_AI_QUOTA : BusinessIncidentService::KIND_AI_ERROR,
                    $errorMsg,
                    (string) $conversation->id,
                );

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
                        'content' => '⚠️ SYSTEM ALERT: The assistant had a temporary problem and could not answer. Our team has been notified.',
                        'status' => 'sent',
                        'metadata' => [
                            'sender_name' => 'System Alert',
                            'is_system_alert' => true,
                            'error_type' => $isQuotaError ? 'quota_exceeded' : 'ai_failure',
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

            // The bot answered, so earlier bot errors for this business are over.
            app(BusinessIncidentService::class)->resolve((string) $conversation->business_id, BusinessIncidentService::BOT_KINDS);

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
        });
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

    /**
     * The conversation lock guarantees nobody else is running this conversation, so a run for this message
     * that is still 'running' belongs to an attempt that died (deploy, out of memory). When the cart or the
     * order draft was touched after that run started, the model would repeat the same changes on retry.
     *
     * @return bool true when the message was handed over (fallback sent, chat flagged) and must not run again
     */
    private function previousAttemptChangedTheOrder(Conversation $conversation, Message $message): bool
    {
        $stale = AiRun::where('conversation_id', $conversation->id)
            ->where('message_id', $message->id)
            ->where('status', 'running')
            ->oldest('created_at')
            ->first();
        if (! $stale) {
            return false;
        }

        $changed = AgentTransaction::where('conversation_id', $conversation->id)->where('updated_at', '>=', $stale->created_at)->exists()
            || Cart::where('conversation_id', $conversation->id)->where('updated_at', '>=', $stale->created_at)->exists();

        if (! $changed) {
            // Nothing happened before it died: safe to answer from scratch.
            AiRun::where('conversation_id', $conversation->id)->where('message_id', $message->id)->where('status', 'running')
                ->update(['status' => 'failed', 'error_message' => 'Worker stopped before changing anything; message retried.']);

            return false;
        }

        $this->failed(new RuntimeException('Previous attempt stopped after changing the order draft; not repeating the turn.'));

        return true;
    }

    /**
     * Stops the bot before any model call when one chat floods it or the business reached its daily budget.
     * A notice goes out at most once per window; messages in between get no reply.
     *
     * @return bool true when the message is handled here and the bot must not run
     */
    private function answerWithLimitNotice(Conversation $conversation, Message $message): bool
    {
        $limits = app(AgentUsageLimits::class);

        if ($limits->conversationRateExceeded($conversation, $message)) {
            $window = max(1, (int) Config::get('agent.limits.conversation_window_minutes', 10));
            Log::warning("ProcessConversationMessage: conversation {$conversation->id} exceeded the message rate limit; the bot is not run.");
            if (! $limits->noticeAlreadySent($conversation, AgentUsageLimits::NOTICE_RATE, $window)) {
                $this->sendDeterministicReply($conversation, $limits->noticeText($conversation, AgentUsageLimits::NOTICE_RATE), [
                    'error_type' => AgentUsageLimits::NOTICE_RATE,
                    'is_deterministic' => true,
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);
            }

            return true;
        }

        // Platform safety limit first (counts nothing), then the plan's `ai_daily_runs` limit, which takes its unit atomically at
        // execution time (so a queued job is judged when it runs, not when it was queued). A refused turn consumes no unit.
        if ($conversation->business && ($limits->businessBudgetReached($conversation->business) || ! app(AiDailyRunQuota::class)->reserve($conversation->business))) {
            Log::warning("ProcessConversationMessage: business {$conversation->business_id} reached its daily bot budget; the bot is not run.");
            $conversation->update(['ai_status' => 'needs_attention']);
            if (! $limits->noticeAlreadySent($conversation, AgentUsageLimits::NOTICE_BUDGET, 60)) {
                $owner = ($conversation->business->metadata ?? [])['fallback_message'] ?? null;
                $this->sendDeterministicReply($conversation, $limits->noticeText($conversation, AgentUsageLimits::NOTICE_BUDGET, $owner), [
                    'error_type' => AgentUsageLimits::NOTICE_BUDGET,
                    'is_deterministic' => true,
                    'source_message_id' => (string) $message->id,
                    'reply_to_message_id' => (string) $message->id,
                ]);
            }

            return true;
        }

        return false;
    }

    /**
     * When the owner turned on "bot only while open" and the business is closed right now, send the owner's
     * fallback message (or a short default) instead of running the bot, at most once an hour per chat.
     * Unknown or invalid hours never block the bot.
     *
     * @return bool true when this message is handled here and the bot must not run
     */
    private function answerWithClosedNotice(Conversation $conversation, Message $message): bool
    {
        $business = $conversation->business;
        $metadata = $business?->metadata ?? [];
        if (! $business || empty($metadata['ai_only_during_open_hours'])) {
            return false;
        }

        $status = app(BusinessOperatingHoursService::class)->resolve($business);
        if (($status['is_open'] ?? null) !== false) {
            return false;
        }

        $recentNotice = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'ai')
            ->where('metadata->error_type', 'closed_hours_notice')
            ->where('created_at', '>=', now()->subHour())
            ->exists();
        if ($recentNotice) {
            Log::info("ProcessConversationMessage: business {$conversation->business_id} is closed; closed notice already sent to conversation {$conversation->id}, staying silent.");

            return true;
        }

        $this->sendDeterministicReply($conversation, $this->closedNoticeText($conversation, $metadata, $status), [
            'error_type' => 'closed_hours_notice',
            'is_deterministic' => true,
            'source_message_id' => (string) $message->id,
            'reply_to_message_id' => (string) $message->id,
        ]);

        return true;
    }

    private function closedNoticeText(Conversation $conversation, array $metadata, array $status): string
    {
        $custom = trim((string) ($metadata['fallback_message'] ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        $open = $status['today_open_time'] ?? null;
        $close = $status['today_close_time'] ?? null;
        $hasTimes = filled($open) && filled($close);
        $language = (string) ConversationLanguage::storedFor($conversation);

        return match ($language) {
            'english' => $hasTimes
                ? "We are closed right now. Our hours today are {$open} to {$close}. Please message us then. Thank you! 🙏"
                : 'We are closed right now. Please message us when we open. Thank you! 🙏',
            'urdu' => $hasTimes
                ? "ہم اس وقت بند ہیں۔ آج ہمارا وقت {$open} سے {$close} تک ہے۔ برائے مہربانی اس وقت پیغام کریں۔ شکریہ! 🙏"
                : 'ہم اس وقت بند ہیں۔ برائے مہربانی کھلنے کے وقت پیغام کریں۔ شکریہ! 🙏',
            default => $hasTimes
                ? "Hum abhi band hain. Aaj hamari timing {$open} se {$close} tak hai. Meharbani karke us waqt message karein. Shukriya! 🙏"
                : 'Hum abhi band hain. Meharbani karke khulne ke waqt message karein. Shukriya! 🙏',
        };
    }

    private function sendDeterministicReply(Conversation $conversation, string $replyText, array $metadata = []): void
    {
        $freshConversation = Conversation::find($conversation->id);
        $isHandoffAck = ! empty($metadata['is_handoff_acknowledgement']);
        if (! $freshConversation || $freshConversation->isBlocked() || ($freshConversation->handling_mode !== 'ai' && ! $isHandoffAck)) {
            Log::info("ProcessConversationMessage: Outgoing deterministic AI response suppressed because conversation {$conversation->id} switched to '{$freshConversation?->handling_mode}' or was blocked.");

            return;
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
