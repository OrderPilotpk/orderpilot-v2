<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Events\BillingDomainEvent;
use App\Models\BillingNotificationOutbox;
use Illuminate\Support\Facades\Log;

class BillingNotificationOutboxService
{
    public function __construct(
        private readonly BillingRecipientResolverService $recipientResolver,
    ) {}

    /**
     * Enqueue billing domain events into the notification outbox with deduplication.
     * Guarantees that failure to enqueue never throws unhandled errors to the caller.
     *
     * @return array<int, BillingNotificationOutbox>
     */
    public function enqueue(BillingDomainEvent $event): array
    {
        try {
            return $this->enqueueLocked($event);
        } catch (\Throwable $e) {
            Log::error('BILLING_NOTIFICATION_OUTBOX_ENQUEUE_ERROR', [
                'event_type' => $event->eventType,
                'business_id' => $event->businessId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array<int, BillingNotificationOutbox>
     */
    private function enqueueLocked(BillingDomainEvent $event): array
    {
        $recipient = $this->recipientResolver->resolve($event->businessId);

        $channels = [];
        if ($recipient && ! empty($recipient['email'])) {
            $channels[BillingNotificationOutbox::CHANNEL_EMAIL] = $recipient['email'];
        }
        if ($recipient && ! empty($recipient['phone'])) {
            $channels[BillingNotificationOutbox::CHANNEL_WHATSAPP] = $recipient['phone'];
        }

        $qualifier = $event->dedupeQualifier !== null ? ":{$event->dedupeQualifier}" : '';

        if (empty($channels)) {
            // Suppressed record when no recipient contact is available
            $dedupeKey = hash('sha256', "{$event->eventType}:{$event->entityId}{$qualifier}:unresolved:no_recipient");
            $outbox = BillingNotificationOutbox::firstOrCreate(
                ['dedupe_key' => $dedupeKey],
                [
                    'business_id' => $event->businessId,
                    'billing_model' => $event->billingModel,
                    'event_type' => $event->eventType,
                    'event_id' => $event->eventId,
                    'entity_type' => $event->entityType,
                    'entity_id' => $event->entityId,
                    'channel' => BillingNotificationOutbox::CHANNEL_INTERNAL,
                    'recipient_type' => 'none',
                    'recipient_address' => 'unresolved',
                    'title' => $this->resolveTitle($event->eventType),
                    'payload' => $this->sanitizePayload($event->payload),
                    'status' => BillingNotificationOutbox::STATUS_SUPPRESSED,
                    'suppression_reason' => 'NO_VALID_RECIPIENT',
                ]
            );

            return [$outbox];
        }

        $created = [];
        $title = $this->resolveTitle($event->eventType);
        $safePayload = $this->sanitizePayload($event->payload);

        foreach ($channels as $channel => $address) {
            $dedupeKey = hash('sha256', "{$event->eventType}:{$event->entityId}{$qualifier}:{$channel}:{$address}");

            $outbox = BillingNotificationOutbox::firstOrCreate(
                ['dedupe_key' => $dedupeKey],
                [
                    'business_id' => $event->businessId,
                    'billing_model' => $event->billingModel,
                    'event_type' => $event->eventType,
                    'event_id' => $event->eventId,
                    'entity_type' => $event->entityType,
                    'entity_id' => $event->entityId,
                    'channel' => $channel,
                    'recipient_type' => $recipient['recipient_type'] ?? 'owner',
                    'recipient_address' => $address,
                    'title' => $title,
                    'payload' => $safePayload,
                    'status' => BillingNotificationOutbox::STATUS_QUEUED,
                    'suppression_reason' => null,
                ]
            );

            $created[] = $outbox;
        }

        return $created;
    }

    /**
     * Resolves user-friendly notification title.
     */
    public function resolveTitle(string $eventType): string
    {
        return match ($eventType) {
            'ppo.statement.bill_ready' => 'Your weekly OrderPilot bill is ready',
            'ppo.statement.pre_due' => 'Your weekly OrderPilot bill is due in 2 days',
            'ppo.statement.due' => 'Your weekly OrderPilot bill is due today',
            'ppo.statement.overdue_3' => 'Your weekly OrderPilot bill is overdue',
            'ppo.statement.overdue_7' => 'Urgent: Your weekly OrderPilot bill is overdue',
            'ppo.payment.submitted' => 'Payment submitted for verification',
            'ppo.payment.verified' => 'Payment verified successfully',
            'ppo.payment.rejected' => 'Payment verification rejected',
            'ppo.payment.reversed' => 'Payment reversed',
            'monthly.subscription.trial_started' => 'Welcome to OrderPilot! Your 14-day free trial has started',
            'monthly.invoice.issued' => 'Your OrderPilot monthly subscription invoice is ready',
            'monthly.invoice.pre_due' => 'Your OrderPilot monthly subscription invoice is due in 2 days',
            'monthly.invoice.due' => 'Your OrderPilot monthly subscription invoice is due today',
            'monthly.invoice.overdue_1' => 'Your OrderPilot monthly invoice is overdue',
            'monthly.payment.submitted' => 'Monthly subscription payment submitted',
            'monthly.payment.verified' => 'Monthly subscription payment verified',
            'monthly.payment.rejected' => 'Monthly subscription payment rejected',
            'monthly.payment.reversed' => 'Monthly subscription payment reversed',
            'monthly.subscription.suspended' => 'OrderPilot service suspended due to unpaid invoice',
            'billing.model.switched' => 'Your OrderPilot billing arrangement has been updated',
            default => 'OrderPilot Billing Notice',
        };
    }

    /**
     * Deep-sanitize payload to prevent logging or storing sensitive proofs, tokens, or credentials.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $sensitiveKeys = [
            'proof', 'proof_url', 'proof_path', 'proof_document_id',
            'token', 'secret', 'password', 'api_key', 'authorization',
            'credential', 'private_key', 'certificate',
        ];

        $sanitized = [];
        foreach ($payload as $key => $val) {
            $lowerKey = strtolower((string) $key);
            foreach ($sensitiveKeys as $sensitive) {
                if (str_contains($lowerKey, $sensitive)) {
                    continue 2;
                }
            }

            if (is_array($val)) {
                $sanitized[$key] = $this->sanitizePayload($val);
            } else {
                $sanitized[$key] = $val;
            }
        }

        return $sanitized;
    }
}
