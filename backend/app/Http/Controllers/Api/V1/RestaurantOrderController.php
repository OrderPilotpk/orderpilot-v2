<?php

namespace App\Http\Controllers\Api\V1;
use App\Support\LikeSearch;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\OrderAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Domain\Restaurant\Services\RestaurantRbacService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Http\Controllers\Controller;
use App\Jobs\CommercialOrderBillingJob;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\DeliveryZoneService;
use App\Services\PaymentReceiptStorageService;
use App\Support\ApiResponse;
use App\Support\PhoneNormalizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RestaurantOrderController extends Controller
{
    public function __construct(
        private readonly ?RestaurantOrderActionService $actionService = null
    ) {
    }

    private function getActionService(): RestaurantOrderActionService
    {
        return $this->actionService ?? app(RestaurantOrderActionService::class);
    }

    /**
     * List all orders for current tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $status = $request->query('status');
        $search = $request->query('search');
        $limit = $request->query('limit');
        $filters = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:end_date'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        // The list carries no status history (37% of its payload, polled every few seconds): only the order drawer shows it, and it
        // reads it from GET /orders/{id}.
        $query = RestaurantOrder::where('business_id', $business->id)
            ->with(['customer', 'items']);

        if ($status && $status !== 'all') {
            if ($status === 'active' || $status === 'open') {
                $query->whereIn('status', RestaurantOrderStateMachine::activeStatuses());
            } else {
                $query->where('status', $status);
            }
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                LikeSearch::where($q, 'order_number', $search);
                LikeSearch::where($q, 'delivery_address', $search, 'or');
                $q->orWhereHas('customer', function ($cq) use ($search) {
                    LikeSearch::where($cq, 'name', $search);
                    LikeSearch::where($cq, 'phone', $search, 'or');
                });
            });
        }

        $timezone = $business->timezone ?: 'Asia/Karachi';
        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::createFromFormat('!Y-m-d', $filters['start_date'], $timezone)->startOfDay()->utc());
        }
        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', Carbon::createFromFormat('!Y-m-d', $filters['end_date'], $timezone)->endOfDay()->utc());
        }

        $page = $request->query('page');
        $perPage = $request->query('per_page', $request->query('limit'));
        if ($perPage) {
            $perPage = min(100, max(1, (int) $perPage));
        }

        if ($page !== null || $request->has('page')) {
            $perPage = $perPage ?: 25;
            $paginator = $query->latest()->paginate($perPage);
            $this->preloadLatestConversations($business->id, collect($paginator->items()));
            $data = collect($paginator->items())->map(fn ($order) => $this->transformOrder($order, withEvents: false))->values()->all();

            return ApiResponse::success($data, [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ]);
        }

        // "Open" orders (status=active, alias open) are never capped: the board must show every one of them.
        if ($status === 'active' || $status === 'open') {
            $orders = $query->latest()->get();
            $this->preloadLatestConversations($business->id, $orders);

            return ApiResponse::success(
                $orders->map(fn ($order) => $this->transformOrder($order, withEvents: false))->values()->all(),
                ['total' => $orders->count(), 'has_more' => false],
            );
        }

        $explicitLimit = $limit ? min(100, max(1, (int) $limit)) : null;
        $includeActive = $request->boolean('include_active') || $explicitLimit === null;
        // Unbounded history is a hazard (the dashboard polls this every few seconds): default 100, hard maximum 200.
        $historyLimit = $explicitLimit ?? 100;
        $total = (clone $query)->count();

        if ($includeActive && (! $status || $status === 'all')) {
            // Every open order (the board needs them all) plus the newest $historyLimit finished ones.
            $activeQuery = (clone $query)->whereNotIn('status', ['completed', 'cancelled']);
            $active = $activeQuery->latest()->get();
            $history = (clone $query)->whereIn('status', ['completed', 'cancelled'])
                ->latest()->limit($historyLimit + 1)->get();
            $hasMore = $history->count() > $historyLimit;
            $orders = $active->concat($history->take($historyLimit))->sortByDesc('created_at')->values();
        } else {
            $orders = $query->latest()->limit(min(200, $historyLimit) + 1)->get();
            $hasMore = $orders->count() > min(200, $historyLimit);
            $orders = $orders->take(min(200, $historyLimit))->values();
        }

        $this->preloadLatestConversations($business->id, $orders);
        $data = $orders->map(fn ($order) => $this->transformOrder($order, withEvents: false))->values()->all();

        return ApiResponse::success($data, ['total' => $total, 'has_more' => $hasMore]);
    }

    /** @var array<string, string>|null customer id => id of that customer's most recently updated conversation */
    private ?array $latestConversationByCustomer = null;

    /** One grouped lookup for every order of the page instead of one query per order. */
    private function preloadLatestConversations(string $businessId, $orders): void
    {
        $customerIds = $orders->filter(fn ($o) => empty($o->conversation_id) && $o->customer_id)->pluck('customer_id')->unique()->values()->all();
        $map = [];
        if ($customerIds !== []) {
            $rows = Conversation::where('business_id', $businessId)
                ->whereIn('customer_id', $customerIds)
                ->orderByDesc('updated_at')
                ->get(['id', 'customer_id']);
            foreach ($rows as $row) {
                $map[$row->customer_id] ??= $row->id;
            }
        }
        $this->latestConversationByCustomer = $map;
    }

    /**
     * Get single order details.
     */
    public function show(string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)
            ->with(['customer', 'items', 'statusEvents'])
            ->findOrFail($id);

        return ApiResponse::success($this->transformOrder($order));
    }

    /**
     * Authenticated endpoint to view or download a private payment receipt.
     * GET /api/v1/restaurant/orders/{id}/receipt
     */
    public function showReceipt(Request $request, string $id): Response
    {
        $business = CurrentBusinessResolver::get();
        $user = $request->user();

        if ($user && ! $user->is_superadmin && ! RestaurantRbacService::can($user, $business, 'orders.view_receipt')) {
            return ApiResponse::error('FORBIDDEN', 'Operators are not permitted to view payment receipts.', 403);
        }

        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        if (empty($order->payment_receipt_path)) {
            return ApiResponse::error('RECEIPT_NOT_FOUND', 'No payment receipt is attached to this order.', 404);
        }

        $storage = app(PaymentReceiptStorageService::class);
        // The type is what the file really is (its signature), never what its name or upload claimed. Only the receipt types are
        // shown inline; anything else is a download. The proof is private: never cached by a shared cache or the browser.
        $headersFor = function (string $head) use ($storage, $order): array {
            $detected = $storage->detectMimeFromSignature($head);
            $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $known = $detected !== null && isset($extensions[$detected]);
            $name = 'receipt-'.(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $order->order_number) ?: 'order').($known ? '.'.$extensions[$detected] : '');

            return [
                'Content-Type' => $known ? $detected : 'application/octet-stream',
                'Content-Disposition' => ($known ? 'inline' : 'attachment').'; filename="'.$name.'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ];
        };

        $fullPath = $storage->resolveReceiptPath($order->payment_receipt_path);
        if ($fullPath && file_exists($fullPath)) {
            $head = (string) @file_get_contents($fullPath, false, null, 0, 64);
            $file = response()->file($fullPath, $headersFor($head));
            $file->headers->set('Cache-Control', 'private, no-store'); // a file response is public by default

            return $file;
        }

        // Receipts stored by a queue worker live on the durable disk (S3 on staging).
        $bytes = $storage->readBytes($order->payment_receipt_path);
        if ($bytes === null) {
            return ApiResponse::error('RECEIPT_NOT_FOUND', 'Payment receipt file not found.', 404);
        }

        return response($bytes, 200, $headersFor($bytes));
    }

    /**
     * Update order status (legacy generic endpoint for backwards compatibility).
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:new,confirmed,preparing,ready,completed,cancelled',
            'reason' => 'nullable|string|max:1000',
            'cancellation_reason' => 'nullable|string|max:1000',
        ]);

        $business = CurrentBusinessResolver::get();

        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);
        $service = $this->getActionService();
        $reason = (string) ($validated['reason'] ?? $validated['cancellation_reason'] ?? '');

        try {
            $updated = match ($validated['status']) {
                'new' => $service->unconfirm($order, $reason ?: 'quick_undo', $request->user()),
                'confirmed' => $service->confirm($order, $request->user()),
                'preparing' => $service->startPreparing($order, $request->user()),
                'ready' => $service->markReady($order, $request->user()),
                'completed' => $service->complete($order, $request->user()),
                'cancelled' => $service->cancel($order, $reason, $request->user()),
            };

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Explicit human confirmation: new/pending -> confirmed.
     * POST /api/v1/restaurant/orders/{id}/confirm
     */
    public function confirm(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->confirm($order, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Controlled undo of confirmation: confirmed -> new.
     * POST /api/v1/restaurant/orders/{id}/unconfirm
     */
    public function unconfirm(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);
        $reason = (string) ($request->input('reason') ?? 'quick_undo');

        try {
            $updated = $this->getActionService()->unconfirm($order, $reason, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Start preparing food: confirmed -> preparing.
     * POST /api/v1/restaurant/orders/{id}/start-preparing
     */
    public function startPreparing(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->startPreparing($order, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Mark order ready: preparing -> ready.
     * POST /api/v1/restaurant/orders/{id}/mark-ready
     */
    public function markReady(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->markReady($order, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Complete order: ready -> completed.
     * POST /api/v1/restaurant/orders/{id}/complete
     */
    public function complete(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->complete($order, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Cancel an active order with required reason.
     * POST /api/v1/restaurant/orders/{id}/cancel
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
            'cancellation_reason' => 'nullable|string|max:1000',
        ]);

        $reason = $validated['reason'] ?? $validated['cancellation_reason'] ?? '';
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->cancel($order, $reason, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Verify manual payment for an order.
     * POST /api/v1/restaurant/orders/{id}/verify-payment
     */
    public function verifyPayment(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->verifyPayment($order, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Mark a dine-in cash/COD order as collected by authorized restaurant staff.
     * POST /api/v1/restaurant/orders/{id}/settle-cash
     */
    public function settleCash(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->settleCash($order, $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    /**
     * Reject manual payment for an order.
     * POST /api/v1/restaurant/orders/{id}/reject-payment
     */
    public function rejectPayment(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        try {
            $updated = $this->getActionService()->rejectPayment($order, $validated['rejection_reason'], $request->user());

            return ApiResponse::success($this->transformOrder($updated));
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN', $e->getMessage() ?: 'Forbidden', 403);
        } catch (\InvalidArgumentException $e) {
            return $this->handleDomainException($e);
        }
    }

    private function handleDomainException(\InvalidArgumentException $e): JsonResponse
    {
        $code = 'DOMAIN_VALIDATION_ERROR';
        $msg = $e->getMessage();
        if (str_contains($msg, ':')) {
            $parts = explode(':', $msg, 2);
            $code = trim($parts[0]);
            $msg = trim($parts[1]);
        }

        return ApiResponse::error($code, $msg, 422);
    }

    /**
     * Send WhatsApp notification to customer and record in message history on order state change.
     */
    private function notifyCustomerOnStatusChange(RestaurantOrder $order, string $newStatus): void
    {
        try {
            $formattedTotal = number_format($order->total);
            $fulfillment = $order->fulfillment_type ?: 'delivery';

            $statusMessages = match ($fulfillment) {
                'pickup' => [
                    'confirmed' => "🎉 Order Confirmed! Aap ka takeaway order #{$order->order_number} (PKR {$formattedTotal}) confirm ho chuka hai.",
                    'preparing' => "👨‍🍳 Order Update: Aap ka takeaway order #{$order->order_number} prepare ho raha hai!",
                    'ready' => "🛍️ Order Ready! Aap ka order #{$order->order_number} pickup ke liye tayyar hai. Counter se collect kar sakte hain!",
                    'completed' => "✅ Order Collected! Aap ka order #{$order->order_number} collect ho chuka hai. Thank you for ordering! ✨",
                    'cancelled' => "⚠️ Order Update: Aap ka order #{$order->order_number} cancel kar diya gaya hai. Agar koi sawal ho toh humein message karein.",
                ],
                'dine_in' => [
                    'confirmed' => "🎉 Order Confirmed! Table {$order->table_number} ka order #{$order->order_number} confirm ho chuka hai.",
                    'preparing' => "👨‍🍳 Kitchen Update: Table {$order->table_number} ka order prepare ho raha hai.",
                    'ready' => "🍽️ Order Ready! Table {$order->table_number} ka order tayyar hai aur serve kiya ja raha hai.",
                    'completed' => "✅ Order Served! Table {$order->table_number} ka order complete ho gaya hai. Enjoy your meal! ✨",
                    'cancelled' => "⚠️ Order Update: Table {$order->table_number} ka order #{$order->order_number} cancel kar diya gaya hai.",
                ],
                default => [
                    'confirmed' => "🎉 Order Confirmed! Aap ka order #{$order->order_number} (PKR {$formattedTotal}) confirm ho chuka hai. Kitchen mein tayyari shuru ho rahi hai!",
                    'preparing' => "👨‍🍳 Order Update: Aap ka order #{$order->order_number} kitchen mein prepare hona shuru ho gaya hai!",
                    'ready' => "🛵 Order Ready! Aap ka order #{$order->order_number} tayyar hai aur delivery rider ke hawale kar diya gaya hai. Unqareeb aap tak pohnch jayega!",
                    'completed' => "✅ Order Delivered! Aap ka order #{$order->order_number} (PKR {$formattedTotal}) successfully deliver ho gaya hai. Taste kaisa laga, zaroor batayiye ga! Thank you for ordering! ✨",
                    'cancelled' => "⚠️ Order Update: Aap ka order #{$order->order_number} cancel kar diya gaya hai. Agar koi sawal ho toh humein message karein.",
                ],
            };

            if (! isset($statusMessages[$newStatus])) {
                return;
            }

            $notificationText = $statusMessages[$newStatus];

            // Find associated conversation
            $conversation = $order->conversation
                ?: Conversation::where('business_id', $order->business_id)
                    ->where('customer_id', $order->customer_id)
                    ->latest('updated_at')
                    ->first();

            if ($conversation) {
                $message = Message::create([
                    'business_id' => $order->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => 'msg_'.(string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'operator',
                    'content' => $notificationText,
                    'message_type' => 'text',
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'sender_name' => 'Order Notification',
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'status' => $newStatus,
                        'fulfillment_type' => $fulfillment,
                    ],
                ]);

                $conversation->update([
                    'last_message_preview' => $notificationText,
                    'last_message_at' => now(),
                ]);

                event(new MessageCreated($message));
                event(new ConversationUpdated($conversation));

                $targetJid = $conversation->canonical_reply_jid
                    ?: $conversation->remote_jid
                    ?: ($order->customer?->whatsapp_jid)
                    ?: ($order->customer?->phone ? (PhoneNormalizer::toDigits($order->customer->phone).'@s.whatsapp.net') : null);

                if ($targetJid && ! $conversation->isTest()) {
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'client_message_id' => $message->client_message_id,
                        'to_jid' => (string) $targetJid,
                    ])->afterCommit();
                }
            } elseif ($order->customer?->phone && ! str_starts_with($order->customer->phone, 'TEST-')) {
                $cleanPhone = PhoneNormalizer::toDigits($order->customer->phone);
                if ($cleanPhone) {
                    $targetJid = $cleanPhone.'@s.whatsapp.net';
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'to_jid' => (string) $targetJid,
                    ])->afterCommit();
                }
            }
        } catch (\Throwable $e) {
            Log::error("[OrderStatusNotification] Failed to dispatch status notification for order {$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Send transactional WhatsApp notification to customer safely without failing the payment action.
     */
    private function sendTransactionalWhatsAppNotification(RestaurantOrder $order, string $notificationText, string $actionType): void
    {
        try {
            // Find associated conversation
            $conversation = $order->conversation
                ?: Conversation::where('business_id', $order->business_id)
                    ->where('customer_id', $order->customer_id)
                    ->latest('updated_at')
                    ->first();

            if ($conversation) {
                $message = Message::create([
                    'business_id' => $order->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => 'msg_'.(string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'operator',
                    'content' => $notificationText,
                    'message_type' => 'text',
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'sender_name' => 'Payment Notification',
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'action' => $actionType,
                        'payment_status' => $order->payment_status,
                    ],
                ]);

                $conversation->update([
                    'last_message_preview' => $notificationText,
                    'last_message_at' => now(),
                ]);

                event(new MessageCreated($message));
                event(new ConversationUpdated($conversation));

                if (! $conversation->isTest()) {
                    $targetJid = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($order->customer?->whatsapp_jid)
                        ?: ($order->customer?->phone ? (PhoneNormalizer::toDigits($order->customer->phone).'@s.whatsapp.net') : null);

                    if ($targetJid) {
                        SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                            'client_message_id' => $message->client_message_id,
                            'to_jid' => (string) $targetJid,
                        ])->afterCommit();
                    } else {
                        Log::warning("[PaymentNotification] No valid WhatsApp target JID for order {$order->id}, customer {$order->customer_id}");
                    }
                }
            } elseif ($order->customer?->phone && ! str_starts_with($order->customer->phone, 'TEST-')) {
                $cleanPhone = PhoneNormalizer::toDigits($order->customer->phone);
                if ($cleanPhone) {
                    $targetJid = $cleanPhone.'@s.whatsapp.net';
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'to_jid' => (string) $targetJid,
                    ])->afterCommit();
                } else {
                    Log::warning("[PaymentNotification] Customer phone invalid for order {$order->id}");
                }
            } else {
                Log::warning("[PaymentNotification] No conversation or customer phone found for order {$order->id}");
            }

        } catch (\Throwable $e) {
            Log::error("[PaymentNotification] Failed to dispatch payment notification for order {$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Store a manually created order from the operator dashboard.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => 'nullable|string',
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'delivery_address' => 'nullable|string',
            'area' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.menu_item_id' => 'nullable|string',
            'items.*.menu_deal_id' => 'nullable|string',
            'items.*.variant_id' => 'nullable|string',
            'items.*.name' => 'required|string',
            'items.*.price' => 'required|numeric',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.variant' => 'nullable|string',
            'items.*.special_instructions' => 'nullable|string',
            'items.*.is_custom_manual_item' => 'nullable|boolean',
            'payment_method' => 'nullable|string',
            'fulfillment_type' => 'nullable|string|in:delivery,pickup,dine_in',
            'notes' => 'nullable|string',
            'override_operating_hours' => 'nullable|boolean',
            'authorized_discount' => 'nullable|array',
            'idempotency_key' => 'nullable|string',
        ]);

        if (empty($validated['customer_id']) && empty($validated['customer_phone'])) {
            return ApiResponse::error(
                'CUSTOMER_REQUIRED',
                'A valid customer_id or customer_phone is required to create a manual order.',
                422
            );
        }

        if (empty($validated['idempotency_key'])) {
            $validated['idempotency_key'] = $request->header('Idempotency-Key') ?: $request->header('X-Idempotency-Key');
        }

        $business = CurrentBusinessResolver::get();
        $user = auth()->user();
        $authContext = OrderAuthorizationContext::forUser($user, $business);

        $orderService = app(RestaurantOrderService::class);
        try {
            $order = $orderService->createManualOrder($business->id, $validated, $authContext);

            return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])), [], 201);
        } catch (\App\Domain\CommercialBilling\Subscriptions\SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (\InvalidArgumentException $e) {
            $msg = $e->getMessage();
            $code = 'DOMAIN_VALIDATION_ERROR';
            if (str_contains($msg, ':')) {
                $parts = explode(':', $msg, 2);
                $code = trim($parts[0]);
            }

            return ApiResponse::error($code, $msg, 422);
        }
    }

    /**
     * Canonical delivery quote endpoint backed only by DeliveryZoneService.
     * POST /api/v1/restaurant/delivery-quote
     */
    public function deliveryQuote(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $area = $request->input('area');
        $address = $request->input('delivery_address');

        $quote = (new DeliveryZoneService)->quote($business, $area ?: $address);

        return ApiResponse::success([
            'status' => $quote['status'],
            'fee' => $quote['fee'],
            'min_order' => $quote['min_order'],
            'matched_zone_id' => $quote['matched_zone_id'],
            'matched_zone_name' => $quote['matched_zone_name'],
        ]);
    }

    /**
     * Transform database model to frontend Order structure.
     */
    private function transformOrder(RestaurantOrder $order, bool $withEvents = true): array
    {
        $items = $order->items->map(function ($item) {
            return [
                'id' => $item->id,
                'menuItemId' => $item->menu_item_id ?? $item->id,
                'name' => $item->item_name_snapshot,
                'price' => (float) $item->unit_price,
                'quantity' => (int) $item->quantity,
                'variant' => $item->variant_name_snapshot,
                'addOns' => $item->add_ons_snapshot ?? [],
                'dealComponents' => $item->deal_snapshot['items'] ?? [],
                'specialInstructions' => $item->special_instructions,
            ];
        })->values()->all();

        $source = match (true) {
            in_array($order->source, ['whatsapp_ai', 'whatsapp']) => 'whatsapp',
            $order->source === 'qr_menu' => 'qr_menu',
            $order->source === 'web' => 'web',
            default => 'manual',
        };

        $conversationId = $order->conversation_id;
        $hasConversation = ! empty($conversationId);
        if (! $hasConversation && $order->customer_id) {
            if ($this->latestConversationByCustomer !== null) {
                $found = $this->latestConversationByCustomer[$order->customer_id] ?? null;
            } else {
                $found = Conversation::where('business_id', $order->business_id)
                    ->where('customer_id', $order->customer_id)
                    ->latest('updated_at')
                    ->value('id');
            }
            if ($found) {
                $conversationId = $found;
                $hasConversation = true;
            }
        }

        $events = $withEvents && $order->relationLoaded('statusEvents')
            ? $order->statusEvents->map(fn ($e) => [
                'id' => $e->id,
                'fromStatus' => $e->from_status,
                'toStatus' => $e->to_status,
                'action' => $e->action,
                'actorId' => $e->actor_id,
                'actorType' => $e->actor_type,
                'reason' => $e->reason,
                'createdAt' => $e->created_at ? $e->created_at->toISOString() : null,
            ])->values()->all()
            : [];

        $data = [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'customerId' => $order->customer_id,
            'customerName' => $order->customer?->name,
            'customerPhone' => $order->customer?->phone ?? '',
            'deliveryAddress' => $order->delivery_address ?? 'Pickup / Counter',
            'area' => $order->area ?? 'General',
            'tableNumber' => $order->table_number,
            'fulfillmentType' => $order->fulfillment_type ?? 'delivery',
            'status' => $order->status,
            'items' => $items,
            'subtotal' => (float) $order->subtotal,
            'deliveryFee' => (float) $order->delivery_fee,
            'discount' => (float) $order->discount,
            'total' => (float) $order->total,
            'paymentMethod' => $order->payment_method,
            'paymentStatus' => $order->payment_status ?? 'pending',
            // The internal storage path is never exposed: only whether a receipt exists, its kind and the authenticated URL.
            'hasPaymentReceipt' => ! empty($order->payment_receipt_path),
            'paymentReceiptKind' => empty($order->payment_receipt_path) ? null : (str_ends_with(strtolower((string) $order->payment_receipt_path), '.pdf') ? 'pdf' : 'image'),
            'paymentReceiptUrl' => $order->payment_receipt_path ? "/api/v1/restaurant/orders/{$order->id}/receipt" : null,
            'paymentReference' => $order->payment_reference,
            'paymentVerifiedAt' => $order->payment_verified_at ? $order->payment_verified_at->toISOString() : null,
            'paymentVerifiedBy' => $order->payment_verified_by,
            'paymentRejectedAt' => $order->payment_rejected_at ? $order->payment_rejected_at->toISOString() : null,
            'paymentRejectionReason' => $order->payment_rejection_reason,
            'cancelledAt' => $order->cancelled_at ? $order->cancelled_at->toISOString() : null,
            'cancelledBy' => $order->cancelled_by,
            'cancellationReason' => $order->cancellation_reason,
            'conversationId' => $conversationId,
            'hasConversation' => $hasConversation,
            'createdAt' => $order->created_at ? $order->created_at->toISOString() : now()->toISOString(),
            'updatedAt' => $order->updated_at ? $order->updated_at->toISOString() : now()->toISOString(),
            'notes' => $order->notes,
            'source' => $source,
        ];

        // A single order (detail, action answers) keeps its history; the list leaves the key out.
        return $withEvents ? $data + ['statusEvents' => $events] : $data;
    }
}
