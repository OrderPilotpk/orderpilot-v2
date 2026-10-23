<?php

namespace App\Jobs;

use App\Domain\Agent\Integration\AgentKernelConversationHandler;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Runtime\BusinessApiRuntimeNotEnabledException;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\Chatbot\Services\ConversationTurnClaimManager;
use App\Domain\Chatbot\Services\ConversationTurnPreflightValidator;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\AiRun;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\WhatsAppConnection;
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
use InvalidArgumentException;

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

            // Agent kernel: owns pinned test conversations, and real Meta Cloud conversations
            // assigned by the staging pilot (flag-gated, off by default, never in production).
            AgentKernelRouting::assignPilot($conversation, $connection);
            if (AgentKernelRouting::handles($conversation)) {
                app(AgentKernelConversationHandler::class)->handle($conversation, $message);

                return;
            }
            if (AgentKernelRouting::isSuspended($conversation)) {
                // Kernel-owned conversation while the kernel is off: never switch architectures mid-conversation.
                $conversation->update(['ai_status' => 'needs_attention']);

                return;
            }

            // 4. Explicit slash control commands bypass the bot; natural-language resets use Reset_Session.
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

            $cart = Cart::where('business_id', $conversation->business_id)
                ->where('conversation_id', $conversation->id)
                ->where('status', 'active')
                ->with(['items', 'customer'])
                ->first();

            $grounder = app(CustomerChoiceGrounder::class);
            $confirmationGuard = app(OrderConfirmationGuard::class);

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
                        $conversation = $conversation->fresh();
                        $meta = $conversation->metadata ?? [];
                        if (isset($meta['pending_order_confirmation'])) {
                            $meta['pending_order_confirmation']['state'] = 'stale';
                            $conversation->update(['metadata' => $meta]);
                        }

                        $siblingAdded = $mutation['sibling_items_added'] ?? [];
                        $nextVariantItem = $mutation['next_variant_item'] ?? null;
                        $unresolvedAmbiguous = $mutation['unresolved_ambiguous'] ?? null;

                        $autoAddedNames = [];
                        $mutationTraces = [[
                            'tool' => 'Add_To_Cart',
                            'result' => $mutation,
                        ]];
                        foreach ($siblingAdded as $sib) {
                            $sibQty = (int) ($sib['quantity'] ?? 1);
                            $autoAddedNames[] = ($sibQty > 1 ? "{$sibQty}x " : '').$sib['name'];
                            $mutationTraces[] = [
                                'tool' => 'Add_To_Cart',
                                'result' => [
                                    'success' => true,
                                    'added_item' => [
                                        'name' => $sib['name'],
                                        'quantity' => $sibQty,
                                        'unit_price' => (float) ($sib['unit_price'] ?? 0),
                                    ],
                                    'total' => (float) ($mutation['total'] ?? 0),
                                ],
                            ];
                        }

                        $addedQty = (int) ($pendingVariant['quantity'] ?? 1);
                        $qtyPrefix = $addedQty > 1 ? "{$addedQty}x " : '';
                        $itemName = $mutation['added_item']['name'] ?? $pendingItem->name;
                        $variantName = $mutation['added_item']['variant'] ?? $resolvedVariant['variant']->name;
                        $firstAddedText = "{$qtyPrefix}{$itemName} ({$variantName})";
                        $allAdded = array_merge([$firstAddedText], $autoAddedNames);
                        $addedListText = implode(', ', $allAdded);
                        $totalFormatted = number_format((float) ($mutation['total'] ?? 0), 0);

                        $ambiguousPrompt = '';
                        if ($unresolvedAmbiguous !== null) {
                            $candNames = collect($unresolvedAmbiguous['candidate_items'] ?? [])->pluck('name')->implode(' ya ');
                            $ambiguousPrompt = " Barah-e-karam {$unresolvedAmbiguous['item_name']} ke liye batayein: {$candNames} mein se kaun sa item?";
                        } elseif ($nextVariantItem) {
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
                        $botReply = $this->composeGroundedMutationReply(
                            $engine,
                            $conversation,
                            $message,
                            $mutationTraces,
                            (float) ($mutation['total'] ?? 0),
                            $unresolvedAmbiguous !== null
                                ? ['item' => (string) ($unresolvedAmbiguous['item_name'] ?? ''), 'options' => collect($unresolvedAmbiguous['candidate_items'] ?? [])->pluck('name')->all()]
                                : ($nextVariantItem
                                    ? ['item' => $nextVariantItem->name, 'options' => $nextVariantItem->variants->filter(fn ($variant) => $variant->is_available !== false)->pluck('name')->all()]
                                    : null),
                            $validation['reply']
                        );
                        $this->sendDeterministicReply($conversation, $botReply, [
                            'intent' => 'variant_clarification_resolved',
                            'is_deterministic' => true,
                            'factual_validation_status' => $validation['status'],
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
                            'receipt' => [
                                'action' => 'add_to_cart',
                                'item_id' => $mutation['added_item']['menu_item_id'] ?? $pendingItem->id,
                                'variant_id' => $resolvedVariant['variant']->id,
                                'cart_version' => $mutation['version'] ?? null,
                                'total' => (float) ($mutation['total'] ?? 0),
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
                        $conversation = $conversation->fresh();

                        $siblingAdded = $mutation['sibling_items_added'] ?? [];
                        $nextVariantItem = $mutation['next_variant_item'] ?? null;
                        $unresolvedAmbiguous = $mutation['unresolved_ambiguous'] ?? null;

                        $additionalNames = [];
                        $mutationTraces = [['tool' => 'Add_To_Cart', 'result' => $mutation]];

                        foreach ($siblingAdded as $sib) {
                            $sibQty = (int) ($sib['quantity'] ?? 1);
                            $additionalNames[] = ($sibQty > 1 ? "{$sibQty}x " : '').$sib['name'];
                            $mutationTraces[] = [
                                'tool' => 'Add_To_Cart',
                                'result' => [
                                    'success' => true,
                                    'added_item' => [
                                        'name' => $sib['name'],
                                        'quantity' => $sibQty,
                                        'unit_price' => (float) ($sib['unit_price'] ?? 0),
                                    ],
                                    'total' => (float) ($mutation['total'] ?? 0),
                                ],
                            ];
                        }

                        $replyText = ($selectedQuantity > 1 ? "{$selectedQuantity}x " : '')
                            .($mutation['added_item']['name'] ?? $selectedItem->name)
                            .(empty($additionalNames) ? '' : ', '.implode(', ', $additionalNames))
                            .' cart mein add kar diye hain. Total: Rs '.number_format((float) ($mutation['total'] ?? 0), 0).'.';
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
                        ], $mutationTraces);
                        $botReply = $this->composeGroundedMutationReply(
                            $engine,
                            $conversation,
                            $message,
                            $mutationTraces,
                            (float) ($mutation['total'] ?? 0),
                            $nextVariantItem
                                ? ['item' => $nextVariantItem->name, 'options' => $nextVariantItem->variants->filter(fn ($variant) => $variant->is_available !== false)->pluck('name')->all()]
                                : null,
                            $validation['reply']
                        );
                        $this->sendDeterministicReply($conversation, $botReply, [
                            'intent' => 'item_clarification_resolved',
                            'is_deterministic' => true,
                            'source_message_id' => (string) $message->id,
                            'reply_to_message_id' => (string) $message->id,
                        ]);

                        return;
                    }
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
                    if (in_array($toolName, ['addtocart', 'adddealtocart', 'updatecartaddons', 'updatequantity', 'removecartitem', 'setdeliveryaddress', 'createorder', 'declineorder'], true)) {
                        $hasCartMutation = true;
                    }
                    if ($toolName === 'browsecatalog') {
                        $resData = $trace['result'] ?? [];
                        if (! empty($trace['args']['send_menu_flyers']) && ! empty($resData['has_flyer_images']) && ! empty($resData['flyer_images'])) {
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

            // Media is a separate customer-visible action. The model must request
            // it through the catalog tool; mutations never send flyer media.
            if ($hasCartMutation) {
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
            if ($checkoutConfirmationTrace !== null && ! empty($result['checkout_summary_ready'])) {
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
     * Issued only after the bot calls Create_Order to prepare the server snapshot.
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

        $facts = $confirmationGuard->formatConfirmationRequiredResponse($pending);
        $missing = app(\App\Domain\AI\Services\CheckoutSummaryFacts::class)->missing($replyText, $facts);
        if ($missing !== []) {
            // Canonicalize summary from authoritative pending snapshot facts
            $lines = ["Order Summary:"];
            foreach ($facts['items'] ?? [] as $it) {
                $itemLine = ($it['quantity'] ?? 1) . 'x ' . ($it['name'] ?? '');
                if (! empty($it['variant'])) {
                    $itemLine .= ' (' . $it['variant'] . ')';
                }
                if (! empty($it['unit_price']) && ! empty($it['line_total'])) {
                    $itemLine .= ' @ Rs ' . number_format((float) $it['unit_price'], 0) . ' = Rs ' . number_format((float) $it['line_total'], 0);
                }
                $lines[] = $itemLine;
            }
            $lines[] = "Subtotal: Rs " . number_format((float) ($facts['subtotal'] ?? 0), 0);
            if (($facts['fulfillment_type'] ?? 'delivery') === 'delivery') {
                $lines[] = "Delivery Fee: Rs " . number_format((float) ($facts['delivery_fee'] ?? 0), 0);
                if (! empty($facts['delivery_address'])) {
                    $lines[] = "Delivery Address: " . $facts['delivery_address'];
                }
            }
            $lines[] = "Payment Method: " . strtoupper((string) ($facts['payment_method'] ?? 'COD'));
            $lines[] = "Total Bill: Rs " . number_format((float) ($facts['total'] ?? 0), 0);
            $lines[] = "Kya main aap ka order confirm kar doon?";
            $replyText = implode("\n", $lines);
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
     * The cart mutation is authoritative; only its customer-facing wording is delegated to the bot.
     * An operational fallback is retained if the model is unavailable or omits verified facts.
     */
    private function composeGroundedMutationReply(
        ChatbotEngine $engine,
        Conversation $conversation,
        Message $message,
        array $toolTraces,
        float $cartTotal,
        ?array $nextChoice,
        string $fallback
    ): string {
        $items = [];
        foreach ($toolTraces as $trace) {
            $added = $trace['result']['added_item'] ?? null;
            if (is_array($added) && ! empty($added['name'])) {
                $items[] = [
                    'name' => (string) $added['name'],
                    'variant' => (string) ($added['variant'] ?? ''),
                    'quantity' => (int) ($added['quantity'] ?? 1),
                ];
            }
        }
        if ($items === []) {
            return $fallback;
        }

        try {
            $result = $engine->respond($conversation->fresh(['business', 'customer']), $message, [
                'authoritative_post_mutation' => [
                    'authorization_context' => ServerIssuedAuthorizationContext::issue(
                        (string) $conversation->business_id,
                        (string) $conversation->id,
                        ServerIssuedAuthorizationContext::OP_CART_REPLY
                    ),
                    'facts' => [
                        'persisted_items' => $items,
                        'cart_total' => $cartTotal,
                        'next_choice' => $nextChoice,
                    ],
                    'tool_traces' => $toolTraces,
                ],
            ]);
            $reply = trim((string) ($result['reply'] ?? ''));
            if (empty($result['success']) || ! empty($result['handoff_required'])
                || ! empty($result['factual_violations']) || $reply === '') {
                return $fallback;
            }
            foreach ($items as $item) {
                if (mb_stripos($reply, $item['name']) === false
                    || ($item['variant'] !== '' && mb_stripos($reply, $item['variant']) === false)) {
                    return $fallback;
                }
            }
            $expectedTotal = round($cartTotal, 2);
            preg_match_all('/(?:\b(?:PKR|Rs\.?)\s*([\d,]+(?:\.\d{1,2})?)|([\d,]+(?:\.\d{1,2})?)\s*(?:PKR|Rs\.?))/iu', $reply, $amountMatches, PREG_SET_ORDER);
            $hasTotal = false;
            foreach ($amountMatches as $match) {
                $amount = (float) str_replace(',', '', ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '0'));
                if (round($amount, 2) === $expectedTotal) {
                    $hasTotal = true;
                    break;
                }
            }
            if (! $hasTotal) {
                return $fallback;
            }
            if ($nextChoice !== null) {
                if (mb_stripos($reply, (string) ($nextChoice['item'] ?? '')) === false || ! str_contains($reply, '?')) {
                    return $fallback;
                }
                foreach ($nextChoice['options'] ?? [] as $option) {
                    if (mb_stripos($reply, (string) $option) === false) {
                        return $fallback;
                    }
                }
            }

            return $reply;
        } catch (\Throwable $e) {
            Log::warning('Grounded cart reply generation failed: '.SensitiveDataRedactor::redact($e->getMessage()));

            return $fallback;
        }
    }

    private function sendDeterministicReply(Conversation $conversation, string $replyText, array $metadata = []): void
    {
        $freshConversation = Conversation::find($conversation->id);
        $isOperationalAck = ! empty($metadata['is_handoff_acknowledgement'])
            || in_array($metadata['error_type'] ?? null, ['ai_failure', 'quota_exceeded'], true);
        if (! $freshConversation || $freshConversation->isBlocked() || ($freshConversation->handling_mode !== 'ai' && ! $isOperationalAck)) {
            Log::info("ProcessConversationMessage: Outgoing deterministic AI response suppressed because conversation {$conversation->id} switched to '{$freshConversation?->handling_mode}' or was blocked.");

            return;
        }

        // Outbound deduplication using authoritative inbound event/message IDs and outbound idempotency keys.
        // Preserves distinct legitimate inbound messages even if content matches.
        $sourceMessageId = $metadata['source_message_id'] ?? null;
        if ($sourceMessageId) {
            $alreadyReplied = Message::where('conversation_id', $conversation->id)
                ->where('direction', 'outbound')
                ->where('sender_type', 'ai')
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
            'Reset_Session',
            'Set_Customer_Name',
            'Submit_Payment_Receipt',
            'Create_Order',
            'Decline_Order',
            'Resolve_Item_Proposal',
        ];

        $usedTools = $result['used_tools'] ?? [];

        return count(array_intersect($usedTools, $mutatingTools)) > 0;
    }
}
