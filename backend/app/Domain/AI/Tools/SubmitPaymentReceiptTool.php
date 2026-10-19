<?php

namespace App\Domain\AI\Tools;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\PaymentReceiptStorageService;
use Illuminate\Support\Facades\DB;

class SubmitPaymentReceiptTool implements AiToolInterface
{
    public function __construct(private readonly PaymentReceiptStorageService $receiptStorage) {}

    public function getName(): string
    {
        return 'Submit_Payment_Receipt';
    }

    public function getDescription(): string
    {
        return 'Attach the current customer image/document to a manual-payment order only when the customer identifies it as a receipt or the visible image clearly is a payment receipt. This requests staff verification; it never verifies payment. Supply order_number if multiple eligible orders exist.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'order_number' => [
                    'type' => 'STRING',
                    'description' => 'Order number specified by the customer, if any.',
                ],
            ],
        ];
    }

    public function execute(array $args, array $context): array
    {
        if (! empty($context['diagnostic_read_only'])) {
            return ['success' => false, 'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE'];
        }

        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;
        $messageId = $context['incoming_message_id'] ?? null;
        $conversation = Conversation::query()->where('business_id', $businessId)->find($conversationId);
        $message = Message::query()
            ->where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('direction', 'inbound')
            ->whereIn('sender_type', ['customer', 'client'])
            ->find($messageId);
        if (! $conversation || ! $message || ! in_array($message->message_type, ['image', 'document'], true)) {
            return ['success' => false, 'error' => 'CURRENT_CUSTOMER_MEDIA_REQUIRED'];
        }

        $relative = str_replace('\\', '/', (string) ($message->metadata['media_path'] ?? ''));
        if ($relative === '' || str_contains($relative, '..')) {
            return ['success' => false, 'error' => 'RECEIPT_MEDIA_UNAVAILABLE'];
        }
        if (str_starts_with($relative, "whatsapp_media/{$businessId}/")) {
            $candidate = storage_path('app/private/'.$relative);
        } elseif (str_starts_with($relative, "private/payment_receipts/receipt_{$businessId}_")) {
            $candidate = storage_path('app/'.$relative);
        } else {
            return ['success' => false, 'error' => 'RECEIPT_MEDIA_UNAVAILABLE'];
        }
        $privateRoot = realpath(storage_path('app/private'));
        $resolved = realpath($candidate);
        if ($privateRoot === false || $resolved === false
            || ! str_starts_with($resolved, $privateRoot.DIRECTORY_SEPARATOR)
            || ! is_file($resolved) || filesize($resolved) > PaymentReceiptStorageService::MAX_FILE_SIZE_BYTES) {
            return ['success' => false, 'error' => 'RECEIPT_MEDIA_UNAVAILABLE'];
        }
        $bytes = file_get_contents($resolved);
        $mime = $bytes === false ? null : $this->receiptStorage->detectMimeFromSignature($bytes);
        if (! in_array($mime, PaymentReceiptStorageService::ALLOWED_MIME_TYPES, true)) {
            return ['success' => false, 'error' => 'UNSUPPORTED_RECEIPT_TYPE'];
        }

        $orderNumber = trim((string) ($args['order_number'] ?? ''));
        $manualMethods = ['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank'];

        return DB::transaction(function () use ($businessId, $conversation, $relative, $orderNumber, $manualMethods) {
            $orders = RestaurantOrder::query()
                ->where('business_id', $businessId)
                ->whereIn('payment_method', $manualMethods)
                ->whereIn('payment_status', ['awaiting_receipt', 'rejected', 'pending'])
                ->where('status', '!=', 'cancelled')
                ->where('created_at', '>=', now()->subHours(48))
                ->where(function ($query) use ($conversation) {
                    $query->where('conversation_id', $conversation->id);
                    if (! $conversation->isTest() && $conversation->customer_id) {
                        $query->orWhere('customer_id', $conversation->customer_id);
                    }
                });
            if ($orderNumber !== '') {
                $orders->where('order_number', $orderNumber);
            }
            $eligible = $orders->orderByDesc('created_at')->lockForUpdate()->get();
            if ($eligible->isEmpty()) {
                return ['success' => false, 'error' => 'NO_ELIGIBLE_MANUAL_PAYMENT_ORDER'];
            }
            if ($eligible->count() > 1) {
                return [
                    'success' => false,
                    'error' => 'RECEIPT_ORDER_CLARIFICATION_REQUIRED',
                    'eligible_order_numbers' => $eligible->pluck('order_number')->all(),
                ];
            }

            $order = $eligible->first();
            $order->update([
                'payment_receipt_path' => $relative,
                'payment_status' => 'verification_pending',
                'payment_rejection_reason' => null,
                'payment_rejected_at' => null,
            ]);
            $conversation->update(['ai_status' => 'awaiting_payment_verification']);

            return [
                'success' => true,
                'receipt_received' => true,
                'order_number' => $order->order_number,
                'payment_status' => 'verification_pending',
                'staff_verification_required' => true,
                'payment_verified' => false,
            ];
        });
    }
}
