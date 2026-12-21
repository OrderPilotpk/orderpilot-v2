<?php

namespace App\Services;
use App\Support\LikeSearch;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\PhoneNormalizer;

class ConversationService
{
    public function getConversations(string $filter = 'all', ?int $limit = null): Collection
    {
        $business = CurrentBusinessResolver::get();

        $query = Conversation::with(['customer', 'messages'])
            ->where('business_id', $business->id);

        $this->applyConversationFilter($query, $filter);
        $this->applyConversationOrdering($query, $filter);

        return $query->when($limit !== null, fn ($q) => $q->limit($limit))->get();
    }

    public function getConversationSummaries(
        int $perPage = 20,
        int $page = 1,
        ?string $search = null,
        string $filter = 'all',
        ?string $customerId = null,
        ?string $phone = null
    ): LengthAwarePaginator {
        $business = CurrentBusinessResolver::get();
        $query = Conversation::with(['customer'])
            ->where('business_id', $business->id);

        if (! empty($customerId)) {
            $query->where('customer_id', $customerId);
        }

        if (! empty($phone)) {
            $normalized = PhoneNormalizer::normalize($phone) ?? trim($phone);
            $cleanDigits = preg_replace('/\D/', '', $phone);
            $query->whereHas('customer', function ($cq) use ($normalized, $cleanDigits, $phone) {
                $cq->where('phone', $normalized)
                    ->orWhere('phone', $phone);
                if (! empty($cleanDigits)) {
                    $cq->orWhere('phone', '+'.$cleanDigits)
                        ->orWhere('phone', $cleanDigits);
                }
            });
        }

        $this->applyConversationFilter($query, $filter);

        if (! empty($search)) {
            $trimmed = trim($search);
            $query->where(function ($q) use ($trimmed) {
                LikeSearch::where($q, 'last_message_preview', $trimmed);
                $q->orWhereHas('customer', function ($cq) use ($trimmed) {
                    LikeSearch::where($cq, 'name', $trimmed);
                    foreach (['phone', 'delivery_area', 'delivery_address'] as $column) {
                        LikeSearch::where($cq, $column, $trimmed, 'or');
                    }
                });
            });
        }

        $this->applyConversationOrdering($query, $filter);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    public function getConversationSummary(string $id): Conversation
    {
        $business = CurrentBusinessResolver::get();

        return Conversation::with(['customer'])
            ->where('business_id', $business->id)
            ->findOrFail($id);
    }

    private function applyConversationFilter($query, string $filter): void
    {
        switch (strtolower(trim($filter))) {
            case 'unread':
                $query->whereNull('archived_at')
                    ->whereNull('blocked_at')
                    ->where(function ($q) {
                        $q->where('unread_count', '>', 0)
                            ->orWhereNotNull('manually_unread_at');
                    });
                break;

            case 'pinned':
                $query->whereNull('archived_at')
                    ->whereNull('blocked_at')
                    ->whereNotNull('pinned_at');
                break;

            case 'archived':
                $query->whereNotNull('archived_at')
                    ->whereNull('blocked_at');
                break;

            case 'blocked':
                $query->whereNotNull('blocked_at');
                break;

            case 'all':
            default:
                $query->whereNull('archived_at')
                    ->whereNull('blocked_at');
                break;
        }
    }

    private function applyConversationOrdering($query, string $filter): void
    {
        $normalized = strtolower(trim($filter));

        if ($normalized === 'archived') {
            $query->orderByDesc('archived_at')->orderByDesc('last_message_at');
        } elseif ($normalized === 'blocked') {
            $query->orderByDesc('blocked_at')->orderByDesc('last_message_at');
        } else {
            // Pinned conversations first, then newest activity
            $query->orderByRaw('CASE WHEN pinned_at IS NOT NULL THEN 0 ELSE 1 END ASC')
                ->orderByDesc('last_message_at');
        }
    }

    public function getConversation(string $id): Conversation
    {
        $business = CurrentBusinessResolver::get();

        $conversation = Conversation::with(['customer'])
            ->where('business_id', $business->id)
            ->findOrFail($id);

        $messagesQuery = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $business->id)
            ->orderBy('created_at', 'asc');

        if ($conversation->cleared_at !== null) {
            $messagesQuery->where('created_at', '>', $conversation->cleared_at);
        }

        $conversation->setRelation('messages', $messagesQuery->get());

        return $conversation;
    }

    public function getConversationMessages(string $id, int $perPage = 50, int $page = 1): LengthAwarePaginator
    {
        $business = CurrentBusinessResolver::get();
        $conv = Conversation::where('business_id', $business->id)->findOrFail($id);

        $query = Message::where('conversation_id', $conv->id)
            ->where('business_id', $business->id)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($conv->cleared_at !== null) {
            $query->where('created_at', '>', $conv->cleared_at);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->reverse()->values());

        return $paginator;
    }

    public function createTestConversation(string $businessId): Conversation
    {
        $testCustomer = Customer::firstOrCreate(
            [
                'business_id' => $businessId,
                'phone' => 'TEST-001',
            ],
            [
                'name' => 'Test Customer',
                'whatsapp_jid' => 'test_customer@test.local',
                'notes' => 'Inbox Test Environment',
                'is_test' => true,
            ]
        );

        if (! $testCustomer->is_test) {
            $testCustomer->update(['is_test' => true]);
        }

        $conversation = Conversation::create([
            'business_id' => $businessId,
            'customer_id' => $testCustomer->id,
            'channel' => 'test',
            'remote_jid' => 'test_customer@test.local',
            'canonical_reply_jid' => 'test_customer@test.local',
            'status' => 'open',
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
            'unread_count' => 0,
            'last_message_at' => now(),
            'last_message_preview' => 'Test conversation started',
            'metadata' => [
                'transport' => 'test',
                'is_test' => true,
            ],
        ]);

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function simulateCustomerMessage(
        Conversation $conversation,
        string $content = '',
        $imageFile = null,
        ?string $imageBase64 = null
    ): Message {
        // Defense in depth: Never allow customer simulation on a real customer conversation
        if (! $conversation->isTest()) {
            throw new \DomainException('Customer simulation is strictly restricted to test conversations.');
        }

        $businessId = $conversation->business_id;
        $clientMessageId = 'msg_'.(string) Str::uuid();

        $metadata = [
            'sender_name' => 'Test Customer',
            'push_name' => 'Test Customer',
            'transport' => 'test',
            'simulated' => true,
            'is_test' => true,
            'simulated_at' => now()->toIso8601String(),
        ];

        $messageType = 'text';

        if ($imageFile) {
            $storage = app(PaymentReceiptStorageService::class);
            $receiptPath = $storage->storeUploadedFile($imageFile, $businessId);
            $metadata['media_path'] = $receiptPath;
            $messageType = 'image';
            if (empty($content)) {
                $content = 'Payment receipt image uploaded';
            }
        } elseif ($imageBase64) {
            $storage = app(PaymentReceiptStorageService::class);
            $receiptPath = $storage->storeBase64($imageBase64, $businessId);
            $metadata['media_path'] = $receiptPath;
            $messageType = 'image';
            if (empty($content)) {
                $content = 'Payment receipt image uploaded';
            }
        }

        $message = Message::create([
            'business_id' => $businessId,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMessageId,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $content,
            'message_type' => $messageType,
            'status' => 'delivered',
            'metadata' => $metadata,
        ]);

        $conversation->update([
            'unread_count' => $conversation->unread_count + 1,
            'last_message_preview' => Str::limit($content, 120),
            'last_message_at' => now(),
        ]);

        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        // Dispatch real AI & order processing pipeline
        ProcessConversationMessage::dispatch($conversation->id, $message->id);

        return $message;
    }

    public function sendMessage(Conversation $conversation, string $content, string $sender = 'operator', ?string $clientMessageId = null): Message
    {
        $businessId = $conversation->business_id;
        $clientMessageId = $clientMessageId ?: 'msg_'.(string) Str::uuid();

        // Check if message with this client_message_id already exists for this business (including soft-deleted records)
        $existing = Message::withTrashed()
            ->where('business_id', $businessId)
            ->where('client_message_id', $clientMessageId)
            ->first();

        if ($existing) {
            // Check for payload / conversation conflict
            if (
                $existing->conversation_id !== $conversation->id ||
                $existing->content !== $content
            ) {
                throw new \InvalidArgumentException("Idempotency conflict: message with client_message_id '{$clientMessageId}' already exists with different payload or conversation.");
            }

            return $existing;
        }

        // Enforce staff sender type to operator server-side
        $senderType = ($sender === 'operator' || ! $conversation->isTest()) ? 'operator' : 'ai';

        try {
            // Persist message record with canonical initial status 'queued' (or 'sent' for internal test simulation)
            $message = Message::create([
                'business_id' => $businessId,
                'conversation_id' => $conversation->id,
                'client_message_id' => $clientMessageId,
                'direction' => 'outbound',
                'sender_type' => $senderType,
                'content' => $content,
                'message_type' => 'text',
                'status' => $conversation->isTest() ? 'sent' : 'queued',
                'metadata' => [
                    'sender_name' => $senderType === 'operator' ? 'Staff Operator' : 'OrderPilot AI',
                ],
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Concurrent race condition: another request just inserted this (business_id, client_message_id)
            $existing = Message::withTrashed()
                ->where('business_id', $businessId)
                ->where('client_message_id', $clientMessageId)
                ->first();

            if ($existing) {
                if (
                    $existing->conversation_id !== $conversation->id ||
                    $existing->content !== $content
                ) {
                    throw new \InvalidArgumentException("Idempotency conflict: message with client_message_id '{$clientMessageId}' already exists with different payload or conversation.");
                }

                return $existing;
            }

            throw $e;
        }

        // Update conversation summary & clear attention flag if staff operator responds
        $conversation->update([
            'ai_status' => 'normal',
            'last_message_preview' => Str::limit($content, 120),
            'last_message_at' => now(),
        ] + ($senderType === 'operator' && $conversation->handling_mode === 'human' ? ['human_last_activity_at' => now()] : []));

        // Dispatch outbound sending job ONLY for real WhatsApp conversations
        if (! $conversation->isTest()) {
            $target = $conversation->canonical_reply_jid
                ?: $conversation->remote_jid
                ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
                ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

            if ($target) {
                SendWhatsAppMessage::dispatch($businessId, (string) $target, $content, [
                    'client_message_id' => $clientMessageId,
                    'to_jid' => (string) $target,
                ]);
            }
        }

        event(new MessageCreated($message));
        event(new ConversationUpdated($conversation));

        return $message;
    }

    public function takeover(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'human',
            'ai_status' => 'normal',
            'human_last_activity_at' => now(),
        ]);

        $this->recordInternalEvent($conversation, 'Restaurant team took over this conversation');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function returnToAi(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
            'human_last_activity_at' => null,
        ]);

        $this->recordInternalEvent($conversation, 'Restaurant team returned conversation to AI');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    /**
     * The team took this chat over and then went quiet: give it back to the assistant so the customer is not left without an
     * answer. Only a chat the team took over (human mode, no open problem) is given back; a chat the assistant handed over that
     * nobody has opened yet keeps waiting for a person (the command that calls this skips it).
     */
    public function returnIdleTakeoverToAi(Conversation $conversation, int $idleMinutes): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
            'human_last_activity_at' => null,
        ]);

        $this->recordInternalEvent($conversation, "No reply from the restaurant team for {$idleMinutes} minutes: the assistant is answering this customer again");

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function pauseAi(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai_paused',
            'human_last_activity_at' => null,
        ]);

        $this->recordInternalEvent($conversation, 'AI paused by restaurant team');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function resumeAi(Conversation $conversation): Conversation
    {
        $conversation->update([
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
            'human_last_activity_at' => null,
        ]);

        $this->recordInternalEvent($conversation, 'AI resumed handling this conversation');

        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function toggleTakeover(Conversation $conversation, bool $takeover): Conversation
    {
        return $takeover ? $this->takeover($conversation) : $this->returnToAi($conversation);
    }

    protected function recordInternalEvent(Conversation $conversation, string $eventText): Message
    {
        $message = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'sys_'.(string) Str::uuid(),
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => $eventText,
            'message_type' => 'system_event',
            'status' => 'sent',
            'metadata' => [
                'is_internal' => true,
                'is_system_event' => true,
                'sender_name' => 'System',
            ],
        ]);

        event(new MessageCreated($message));

        return $message;
    }

    public function pin(Conversation $conversation): Conversation
    {
        $conversation->update(['pinned_at' => now()]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function unpin(Conversation $conversation): Conversation
    {
        $conversation->update(['pinned_at' => null]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function archive(Conversation $conversation): Conversation
    {
        $conversation->update(['archived_at' => now()]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function unarchive(Conversation $conversation): Conversation
    {
        $conversation->update(['archived_at' => null]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function markAsRead(Conversation $conversation): Conversation
    {
        $conversation->update([
            'unread_count' => 0,
            'manually_unread_at' => null,
        ]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function markAsUnread(Conversation $conversation): Conversation
    {
        $conversation->update(['manually_unread_at' => now()]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function block(Conversation $conversation, ?string $userId = null): Conversation
    {
        $conversation->update([
            'blocked_at' => now(),
            'blocked_by' => $userId,
        ]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function unblock(Conversation $conversation): Conversation
    {
        $conversation->update([
            'blocked_at' => null,
            'blocked_by' => null,
        ]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function clearChat(Conversation $conversation, ?string $userId = null): Conversation
    {
        $conversation->update([
            'cleared_at' => now(),
            'cleared_by' => $userId,
            'unread_count' => 0,
            'manually_unread_at' => null,
            'last_message_preview' => 'Chat cleared',
        ]);
        event(new ConversationUpdated($conversation));

        return $conversation;
    }

    public function searchMessages(Conversation $conversation, string $query, int $limit = 50): Collection
    {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return new Collection;
        }

        $messagesQuery = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $conversation->business_id)
            ->orderBy('created_at', 'asc');
        LikeSearch::where($messagesQuery, 'content', $trimmed);

        if ($conversation->cleared_at !== null) {
            $messagesQuery->where('created_at', '>', $conversation->cleared_at);
        }

        return $messagesQuery->limit($limit)->get();
    }

    public function getMessageContext(Conversation $conversation, string $messageId, int $before = 25, int $after = 25): array
    {
        $targetMessage = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $conversation->business_id)
            ->findOrFail($messageId);

        if ($targetMessage->trashed() || $targetMessage->deleted_at !== null) {
            abort(404, 'Target message has been deleted.');
        }

        if ($conversation->cleared_at !== null && $targetMessage->created_at->lte($conversation->cleared_at)) {
            abort(404, 'Target message is not accessible in current chat history.');
        }

        // Fetch bounded window before target message
        $beforeQuery = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $conversation->business_id)
            ->where(function ($q) use ($targetMessage) {
                $q->where('created_at', '<', $targetMessage->created_at)
                    ->orWhere(function ($q2) use ($targetMessage) {
                        $q2->where('created_at', $targetMessage->created_at)
                            ->where('id', '<', $targetMessage->id);
                    });
            })
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($conversation->cleared_at !== null) {
            $beforeQuery->where('created_at', '>', $conversation->cleared_at);
        }

        $beforeMessages = $beforeQuery->limit($before)->get()->reverse()->values();

        // Fetch bounded window after target message
        $afterQuery = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $conversation->business_id)
            ->where(function ($q) use ($targetMessage) {
                $q->where('created_at', '>', $targetMessage->created_at)
                    ->orWhere(function ($q2) use ($targetMessage) {
                        $q2->where('created_at', $targetMessage->created_at)
                            ->where('id', '>', $targetMessage->id);
                    });
            })
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc');

        $afterMessages = $afterQuery->limit($after)->get();

        $hasMoreBefore = $beforeMessages->count() >= $before;
        $hasMoreAfter = $afterMessages->count() >= $after;

        $allMessages = $beforeMessages->concat([$targetMessage])->concat($afterMessages);
        $formatted = $allMessages->map(fn (Message $m) => $this->formatMessage($m))->all();

        return [
            'target_id' => $targetMessage->id,
            'messages' => $formatted,
            'has_more_before' => $hasMoreBefore,
            'has_more_after' => $hasMoreAfter,
        ];
    }

    public function bulkDeleteMessages(Conversation $conversation, array $messageIds, ?string $userId = null): int
    {
        $uniqueIds = array_values(array_unique(array_filter($messageIds)));
        if (empty($uniqueIds)) {
            return 0;
        }

        return DB::transaction(function () use ($conversation, $uniqueIds, $userId) {
            $messages = Message::where('conversation_id', $conversation->id)
                ->where('business_id', $conversation->business_id)
                ->whereIn('id', $uniqueIds)
                ->get();

            if ($messages->count() !== count($uniqueIds)) {
                abort(422, 'One or more selected messages do not belong to this conversation.');
            }

            $deletedCount = 0;
            foreach ($messages as $message) {
                $message->update(['deleted_by' => $userId]);
                $message->delete(); // Triggers soft delete
                $deletedCount++;
            }

            return $deletedCount;
        });
    }

    public function getActiveOrder(Conversation $conversation): ?array
    {
        $business = CurrentBusinessResolver::get();
        $customerId = $conversation->customer_id;
        $isTest = $conversation->isTest();

        $activeStatuses = RestaurantOrderStateMachine::activeStatuses();

        $ordersQuery = RestaurantOrder::with(['items'])
            ->where('business_id', $business->id)
            ->whereIn('status', $activeStatuses);

        if ($isTest) {
            // In test mode, match conversation_id or customer_id
            $ordersQuery->where(function ($q) use ($conversation, $customerId) {
                $q->where('conversation_id', $conversation->id);
                if ($customerId) {
                    $q->orWhere('customer_id', $customerId);
                }
            });
        } else {
            // Real customer: strictly is_test = false, match by customer_id
            if (! $customerId) {
                return null;
            }
            $ordersQuery->where('customer_id', $customerId)
                ->where('is_test', false);
        }

        $activeOrders = $ordersQuery->orderByDesc('created_at')->get();

        if ($activeOrders->isEmpty()) {
            return null;
        }

        $primaryOrder = $activeOrders->first();
        $totalActiveCount = $activeOrders->count();

        $items = $primaryOrder->items->map(function (RestaurantOrderItem $item) {
            return [
                'id' => $item->id,
                'name' => $item->item_name_snapshot,
                'quantity' => $item->quantity,
                'unitPrice' => (float) $item->unit_price,
                'variantName' => $item->variant_name_snapshot,
                'addOns' => $item->add_ons_snapshot ?? [],
                'lineTotal' => (float) $item->line_total,
                'specialInstructions' => $item->special_instructions,
            ];
        })->all();

        return [
            'id' => $primaryOrder->id,
            'orderNumber' => $primaryOrder->order_number,
            'status' => $primaryOrder->status,
            'fulfillmentType' => $primaryOrder->fulfillment_type ?: 'delivery',
            'deliveryAddress' => $primaryOrder->delivery_address,
            'area' => $primaryOrder->area,
            'subtotal' => (float) $primaryOrder->subtotal,
            'deliveryFee' => (float) $primaryOrder->delivery_fee,
            'discount' => (float) $primaryOrder->discount,
            'total' => (float) $primaryOrder->total,
            'paymentMethod' => $primaryOrder->payment_method ?: 'cod',
            'paymentStatus' => $primaryOrder->payment_status ?: 'pending',
            'placedAt' => $primaryOrder->placed_at?->toIso8601String() ?? $primaryOrder->created_at->toIso8601String(),
            'items' => $items,
            'activeOrdersCount' => $totalActiveCount,
        ];
    }

    public function formatSummaryForFrontend(Conversation $conv): array
    {
        $customer = $conv->customer;
        $isTest = $conv->isTest();

        return [
            'id' => $conv->id,
            'customerId' => $customer?->id ?? ($isTest ? 'test_customer' : null),
            'customerName' => $customer?->name ?? ($isTest ? 'Test Customer' : 'Unknown Customer'),
            'customerPhone' => $customer?->phone ?? null,
            'area' => $customer?->delivery_area ?? $customer?->area ?? ($isTest ? 'Test Mode' : null),
            'unreadCount' => $conv->unread_count ?? 0,
            'lastMessage' => $conv->last_message_preview ?? '',
            'lastMessageTime' => $conv->last_message_at ? $conv->last_message_at->diffForHumans() : 'Recently',
            'lastMessageAt' => $conv->last_message_at?->toIso8601String(),
            'handlingMode' => $conv->handling_mode,
            'isAiHandled' => $conv->handling_mode === 'ai',
            'isAiPaused' => $conv->handling_mode === 'ai_paused',
            'isTakeoverActive' => $conv->handling_mode === 'human',
            'humanLastActivityAt' => $conv->handling_mode === 'human' ? $conv->human_last_activity_at?->toIso8601String() : null,
            'aiStatus' => $conv->ai_status ?? 'normal',
            'isPinned' => $conv->isPinned(),
            'pinnedAt' => $conv->pinned_at?->toIso8601String(),
            'isArchived' => $conv->isArchived(),
            'archivedAt' => $conv->archived_at?->toIso8601String(),
            'isBlocked' => $conv->isBlocked(),
            'blockedAt' => $conv->blocked_at?->toIso8601String(),
            'isManuallyUnread' => $conv->isManuallyUnread(),
            'manuallyUnreadAt' => $conv->manually_unread_at?->toIso8601String(),
            'clearedAt' => $conv->cleared_at?->toIso8601String(),
            'tags' => $isTest ? ['Test Mode'] : ['WhatsApp'],
            'isTest' => $isTest,
        ];
    }

    public function formatMessage(Message $m): array
    {
        $sender = $m->direction === 'inbound'
            ? 'customer'
            : ($m->sender_type === 'system' ? 'system' : ($m->sender_type === 'operator' ? 'operator' : 'ai'));

        $isSystemEvent = $m->message_type === 'system_event' || ! empty($m->metadata['is_system_event']);

        $mediaPath = $m->media_path ?? $m->metadata['media_path'] ?? $m->metadata['voice_file_path'] ?? null;
        $mediaUrl = null;

        if (! empty($mediaPath)) {
            $mediaUrl = "/api/v1/conversations/{$m->conversation_id}/messages/{$m->id}/media";
        } elseif (! empty($m->metadata['file_path'])) {
            // Canonical menu flyer storage reference: generate fresh presigned URL at API response time
            $flyerService = app(MenuFlyerService::class);
            $disk = $m->metadata['storage_disk'] ?? $flyerService->getDefaultDisk();
            $mediaUrl = $flyerService->generateUrl($disk, $m->metadata['file_path']);
        } elseif (! empty($m->metadata['media_url'])) {
            $mediaUrl = $m->metadata['media_url'];
        } elseif (str_starts_with((string) $m->content, 'http')) {
            $mediaUrl = $m->content;
        }

        return [
            'id' => $m->id,
            'conversationId' => $m->conversation_id,
            'sender' => $sender,
            'senderName' => $m->metadata['sender_name'] ?? ($m->direction === 'inbound' ? ($m->metadata['push_name'] ?? 'Customer') : ($isSystemEvent ? 'System' : 'OrderPilot')),
            'content' => $m->content,
            'messageType' => $m->message_type,
            'mediaUrl' => $mediaUrl,
            'fileName' => $m->metadata['file_name'] ?? null,
            'timestamp' => $m->created_at->format('h:i A'),
            'createdAt' => $m->created_at->toIso8601String(),
            'status' => in_array($m->status, ['queued', 'sent', 'delivered', 'read', 'failed', 'received']) ? $m->status : ($m->status ?: 'sent'),
            'isSystemAlert' => ($m->sender_type === 'system' || ! empty($m->metadata['is_system_alert'])) && ! $isSystemEvent,
            'isSystemEvent' => $isSystemEvent,
        ];
    }

    public function formatForFrontend(Conversation $conv): array
    {
        $summary = $this->formatSummaryForFrontend($conv);

        $messages = $conv->relationLoaded('messages')
            ? $conv->messages->sortBy('created_at')->values()->map(fn (Message $m) => $this->formatMessage($m))->all()
            : [];

        $summary['messages'] = $messages;

        return $summary;
    }
}
