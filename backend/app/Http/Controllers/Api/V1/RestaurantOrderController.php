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

            if ($targetJid) {
                SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                    'client_message_id' => $message->client_message_id,
                    'to_jid' => (string) $targetJid,
                ]);
            }
        } elseif ($order->customer?->phone) {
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
     * Create a new manual order.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'delivery_address' => 'nullable|string',
            'area' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.menu_item_id' => 'nullable|string',
            'items.*.name' => 'required|string',
            'items.*.price' => 'required|numeric',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.variant' => 'nullable|string',
            'items.*.special_instructions' => 'nullable|string',
            'subtotal' => 'nullable|numeric',
            'delivery_fee' => 'nullable|numeric',
            'discount' => 'nullable|numeric',
            'total' => 'nullable|numeric',
            'payment_method' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $businessId = CurrentBusinessResolver::id();

        // Generate Order Number
        $count = RestaurantOrder::where('business_id', $businessId)->count() + 1;
        $orderNumber = 'OP-' . str_pad((string) $count, 4, '0', STR_PAD_LEFT);

        // Find or create customer if phone provided
        $customerId = null;
        if (!empty($validated['customer_phone'])) {
            $customer = Customer::firstOrCreate(
                ['phone' => $validated['customer_phone'], 'business_id' => $businessId],
                [
                    'name' => $validated['customer_name'] ?? 'Walk-in Customer',
                    'address' => $validated['delivery_address'] ?? null,
                    'area' => $validated['area'] ?? null,
                ]
            );
            $customerId = $customer->id;
        }

        $subtotal = $validated['subtotal'] ?? 0;
        if ($subtotal == 0) {
            foreach ($validated['items'] as $item) {
                $subtotal += ($item['price'] * $item['quantity']);
            }
        }
        $deliveryFee = $validated['delivery_fee'] ?? 0;
        $discount = $validated['discount'] ?? 0;
        $total = $validated['total'] ?? ($subtotal + $deliveryFee - $discount);

        $order = RestaurantOrder::create([
            'business_id' => $businessId,
            'order_number' => $orderNumber,
            'customer_id' => $customerId,
            'status' => 'new',
            'fulfillment_type' => 'delivery',
            'delivery_address' => $validated['delivery_address'] ?? 'Counter Pickup',
            'area' => $validated['area'] ?? 'Counter',
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'discount' => $discount,
            'total' => $total,
            'payment_method' => $validated['payment_method'] ?? 'cod',
            'payment_status' => 'pending',
            'source' => 'manual',
            'notes' => $validated['notes'] ?? null,
            'placed_at' => now(),
        ]);

        foreach ($validated['items'] as $item) {
            RestaurantOrderItem::create([
                'restaurant_order_id' => $order->id,
                'menu_item_id' => $item['menu_item_id'] ?? null,
                'item_name_snapshot' => $item['name'],
                'unit_price' => $item['price'],
                'quantity' => $item['quantity'],
                'variant_name_snapshot' => $item['variant'] ?? null,
                'special_instructions' => $item['special_instructions'] ?? null,
                'line_total' => $item['price'] * $item['quantity'],
            ]);
        }

        return ApiResponse::success($this->transformOrder($order->fresh(['customer', 'items'])), [], 201);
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

        $source = in_array($order->source, ['whatsapp_ai', 'whatsapp']) ? 'whatsapp' : 'manual';

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'customerId' => $order->customer_id ?? 'cust_guest',
            'customerName' => $order->customer?->name ?? 'WhatsApp Customer',
            'customerPhone' => $order->customer?->phone ?? '',
            'deliveryAddress' => $order->delivery_address ?? 'Pickup / Counter',
            'area' => $order->area ?? 'General',
            'status' => $order->status,
            'items' => $items,
            'subtotal' => (float) $order->subtotal,
            'deliveryFee' => (float) $order->delivery_fee,
            'discount' => (float) $order->discount,
            'total' => (float) $order->total,
            'paymentMethod' => $order->payment_method ?? 'cod',
            'paymentStatus' => $order->payment_status ?? 'pending',
            'createdAt' => $order->created_at ? $order->created_at->toISOString() : now()->toISOString(),
            'updatedAt' => $order->updated_at ? $order->updated_at->toISOString() : now()->toISOString(),
            'notes' => $order->notes,
            'source' => $source,
        ];
    }
}
