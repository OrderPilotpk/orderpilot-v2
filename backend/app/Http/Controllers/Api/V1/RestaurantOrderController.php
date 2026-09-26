<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RestaurantOrderController extends Controller
{
    /**
     * List all orders for current tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $search = $request->query('search');
        $limit = $request->query('limit');

        $query = RestaurantOrder::with(['customer', 'items']);

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('delivery_address', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        if ($limit) {
            $query->limit(min(100, max(1, (int) $limit)));
        }

        $orders = $query->latest()->get();

        $data = $orders->map(fn ($order) => $this->transformOrder($order))->values()->all();

        return ApiResponse::success($data);
    }

    /**
     * Get single order details.
     */
    public function show(string $id): JsonResponse
    {
        $order = RestaurantOrder::with(['customer', 'items'])->findOrFail($id);
        return ApiResponse::success($this->transformOrder($order));
    }

    /**
     * Update order status (Kanban stage change or status update).
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:new,confirmed,preparing,ready,completed,cancelled',
        ]);

        $order = RestaurantOrder::with(['customer', 'items', 'conversation'])->findOrFail($id);

        $oldStatus = $order->status;
        $newStatus = $validated['status'];

        try {
            \App\Domain\Restaurant\Services\RestaurantOrderStateMachine::assertCanTransition($oldStatus, $newStatus);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_ORDER_STATUS_TRANSITION', $e->getMessage(), 422);
        }

        if ($oldStatus === $newStatus) {
            return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])));
        }

        $updateData = ['status' => $newStatus];
        if ($newStatus === 'completed' && !$order->completed_at) {
            $updateData['completed_at'] = now();
        }

        $order->update($updateData);

        // Update Customer metrics (LTV, total orders, last active timestamp)
        if ($customer = $order->customer) {
            $customerOrders = RestaurantOrder::where('customer_id', $customer->id)
                ->where('status', '!=', 'cancelled')
                ->get();

            $customer->update([
                'total_orders' => $customerOrders->count(),
                'total_spend' => (float) $customerOrders->sum('total'),
                'last_active_at' => now(),
            ]);
        }

        // Send WhatsApp notification if status changed
        if ($oldStatus !== $newStatus) {
            $this->notifyCustomerOnStatusChange($order, $newStatus);
        }

        return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])));
    }

    /**
     * Verify manual payment for an order.
     * POST /api/v1/orders/{id}/verify-payment
     */
    public function verifyPayment(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        // Prevent duplicate verification / invalid state transition
        if ($order->payment_status === 'paid') {
            return ApiResponse::error(
                'PAYMENT_ALREADY_VERIFIED',
                'This order payment has already been verified and marked as paid.',
                422
            );
        }

        try {
            \App\Domain\Restaurant\Services\RestaurantOrderStateMachine::assertPaymentVerificationAllowed($order);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('PAYMENT_VERIFICATION_NOT_ALLOWED', $e->getMessage(), 422);
        }

        $isManualOnline = in_array(strtolower($order->payment_method), ['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank', 'manual_online'], true);

        // For receipt-required manual online payments, require verification_pending AND payment_receipt_path
        if ($isManualOnline) {
            if ($order->payment_status !== 'verification_pending' || empty($order->payment_receipt_path)) {
                return ApiResponse::error(
                    'RECEIPT_REQUIRED',
                    'Payment receipt must be uploaded and in verification_pending status before payment can be verified.',
                    422
                );
            }
        } else {
            if (!in_array($order->payment_status, ['verification_pending', 'pending'], true)) {
                return ApiResponse::error(
                    'INVALID_PAYMENT_STATUS',
                    "Order payment cannot be verified from status '{$order->payment_status}'.",
                    422
                );
            }
        }

        $userId = $request->user()?->id;

        $updateData = [
            'payment_status' => 'paid',
            'payment_verified_at' => now(),
            'payment_verified_by' => $userId,
            'payment_rejected_at' => null,
            'payment_rejection_reason' => null,
        ];

        $nextStatus = \App\Domain\Restaurant\Services\RestaurantOrderStateMachine::statusAfterPaymentVerification((string) $order->status);
        if ($nextStatus !== null) {
            $updateData['status'] = $nextStatus;
        }

        $order->update($updateData);

        // Dispatch transactional notification to customer
        $formattedTotal = number_format($order->total);
        $notificationText = "Payment verify ho gayi ✅\nOrder {$order->order_number} confirm ho gaya hai.\nPaid: {$formattedTotal} PKR.";
        $this->sendTransactionalWhatsAppNotification($order, $notificationText, 'payment_verified');

        return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])));
    }

    /**
     * Reject manual payment for an order.
     * POST /api/v1/orders/{id}/reject-payment
     */
    public function rejectPayment(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        $business = CurrentBusinessResolver::get();
        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        if ($order->payment_status === 'paid') {
            return ApiResponse::error(
                'PAYMENT_ALREADY_PAID',
                'Cannot reject a payment that has already been verified and paid.',
                422
            );
        }

        if ($order->payment_status === 'rejected') {
            return ApiResponse::error(
                'PAYMENT_ALREADY_REJECTED',
                'This payment has already been rejected.',
                422
            );
        }

        try {
            \App\Domain\Restaurant\Services\RestaurantOrderStateMachine::assertPaymentVerificationAllowed($order);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error('PAYMENT_REJECTION_NOT_ALLOWED', $e->getMessage(), 422);
        }

        $order->update([
            'payment_status' => 'rejected',
            'payment_rejected_at' => now(),
            'payment_rejection_reason' => $validated['rejection_reason'],
        ]);

        // Dispatch transactional notification to customer
        $notificationText = "Payment verify nahi ho saki.\nReason: {$validated['rejection_reason']}\nPlease correct payment/receipt bhej dein.";
        $this->sendTransactionalWhatsAppNotification($order, $notificationText, 'payment_rejected');

        return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])));
    }

    /**
     * Send WhatsApp notification to customer and record in message history on order state change.
     */
    private function notifyCustomerOnStatusChange(RestaurantOrder $order, string $newStatus): void
    {
        $formattedTotal = number_format($order->total);
        $statusMessages = [
            'confirmed' => "🎉 Order Confirmed! Aap ka order #{$order->order_number} (PKR {$formattedTotal}) confirm ho chuka hai. Kitchen mein tayyari shuru ho rahi hai!",
            'preparing' => "👨‍🍳 Order Update: Aap ka order #{$order->order_number} kitchen mein prepare hona shuru ho gaya hai!",
            'ready' => "🛵 Order Ready! Aap ka order #{$order->order_number} tayyar hai aur delivery rider ke hawale kar diya gaya hai. Unqareeb aap tak pohnch jayega!",
            'completed' => "✅ Order Delivered! Aap ka order #{$order->order_number} (PKR {$formattedTotal}) successfully deliver ho gaya hai. Taste kaisa laga, zaroor batayiye ga! Thank you for ordering! ✨",
            'cancelled' => "⚠️ Order Update: Aap ka order #{$order->order_number} cancel kar diya gaya hai. Agar koi sawal ho toh humein message karein.",
        ];

        if (!isset($statusMessages[$newStatus])) {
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
                'client_message_id' => 'msg_' . (string) Str::uuid(),
                'direction' => 'outbound',
                'sender_type' => 'operator',
                'content' => $notificationText,
                'message_type' => 'text',
                'status' => 'sent',
                'metadata' => [
                    'sender_name' => 'Order Notification',
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => $newStatus,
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
                ?: ($order->customer?->phone ? (preg_replace('/\D/', '', $order->customer->phone) . '@s.whatsapp.net') : null);

            if ($targetJid && !$conversation->isTest()) {
                SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                    'client_message_id' => $message->client_message_id,
                    'to_jid' => (string) $targetJid,
                ]);
            }
        } elseif ($order->customer?->phone && !str_starts_with($order->customer->phone, 'TEST-')) {
            $cleanPhone = preg_replace('/\D/', '', $order->customer->phone);
            if ($cleanPhone) {
                $targetJid = $cleanPhone . '@s.whatsapp.net';
                SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                    'to_jid' => (string) $targetJid,
                ]);
            }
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
                    'client_message_id' => 'msg_' . (string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'operator',
                    'content' => $notificationText,
                    'message_type' => 'text',
                    'status' => 'sent',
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

                if (!$conversation->isTest()) {
                    $targetJid = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($order->customer?->whatsapp_jid)
                        ?: ($order->customer?->phone ? (preg_replace('/\D/', '', $order->customer->phone) . '@s.whatsapp.net') : null);

                    if ($targetJid) {
                        SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                            'client_message_id' => $message->client_message_id,
                            'to_jid' => (string) $targetJid,
                        ]);
                    } else {
                        Log::warning("[PaymentNotification] No valid WhatsApp target JID for order {$order->id}, customer {$order->customer_id}");
                    }
                }
            } elseif ($order->customer?->phone && !str_starts_with($order->customer->phone, 'TEST-')) {
                $cleanPhone = preg_replace('/\D/', '', $order->customer->phone);
                if ($cleanPhone) {
                    $targetJid = $cleanPhone . '@s.whatsapp.net';
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'to_jid' => (string) $targetJid,
                    ]);
                } else {
                    Log::warning("[PaymentNotification] Customer phone invalid for order {$order->id}");
                }
            } else {
                Log::warning("[PaymentNotification] No conversation or customer phone found for order {$order->id}");
            }
        } catch (\Throwable $e) {
            Log::error("[PaymentNotification] Failed to dispatch payment notification for order {$order->id}: " . $e->getMessage(), [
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
            'fulfillment_type' => 'nullable|string',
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
        $authContext = \App\Domain\Restaurant\Services\OrderAuthorizationContext::forUser($user, $business);

        $orderService = app(\App\Domain\Restaurant\Services\RestaurantOrderService::class);
        try {
            $order = $orderService->createManualOrder($business->id, $validated, $authContext);
            return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])), [], 201);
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

        $quote = (new \App\Services\DeliveryZoneService())->quote($business, $area ?: $address);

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
    private function transformOrder(RestaurantOrder $order): array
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
                'specialInstructions' => $item->special_instructions,
            ];
        })->values()->all();

        $source = match (true) {
            in_array($order->source, ['whatsapp_ai', 'whatsapp']) => 'whatsapp',
            $order->source === 'qr_menu' => 'qr_menu',
            default => 'manual',
        };

        return [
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
            'paymentReceiptPath' => $order->payment_receipt_path,
            'paymentReference' => $order->payment_reference,
            'paymentVerifiedAt' => $order->payment_verified_at ? $order->payment_verified_at->toISOString() : null,
            'paymentVerifiedBy' => $order->payment_verified_by,
            'paymentRejectedAt' => $order->payment_rejected_at ? $order->payment_rejected_at->toISOString() : null,
            'paymentRejectionReason' => $order->payment_rejection_reason,
            'createdAt' => $order->created_at ? $order->created_at->toISOString() : now()->toISOString(),
            'updatedAt' => $order->updated_at ? $order->updated_at->toISOString() : now()->toISOString(),
            'notes' => $order->notes,
            'source' => $source,
        ];
    }
}
