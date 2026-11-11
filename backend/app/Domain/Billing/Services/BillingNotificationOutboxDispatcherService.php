<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Contracts\BillingNotificationTransportInterface;
use App\Models\BillingNotificationOutbox;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class BillingNotificationOutboxDispatcherService
{
    public function __construct(
        private readonly BillingNotificationPreflightGuard $preflightGuard,
        private readonly BillingNotificationTransportInterface $transport,
    ) {}

    /**
     * Process eligible pending and retryable notification outbox items.
     *
     * @return array{
     *     processed: int,
     *     sent: int,
     *     suppressed: int,
     *     failed: int,
     *     exhausted: int
     * }
     */
    public function processPending(int $limit = 100, ?CarbonInterface $now = null): array
    {
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        $stats = [
            'processed' => 0,
            'sent' => 0,
            'suppressed' => 0,
            'failed' => 0,
            'exhausted' => 0,
        ];

        $candidates = BillingNotificationOutbox::pending()
            ->orderBy('created_at', 'asc')
            ->limit($limit)
            ->pluck('id');

        foreach ($candidates as $id) {
            $stats['processed']++;

            $item = DB::transaction(function () use ($id, $now): ?BillingNotificationOutbox {
                $outbox = BillingNotificationOutbox::query()->lockForUpdate()->find($id);
                if (! $outbox) {
                    return null;
                }

                // Check eligibility under lock
                $isQueued = $outbox->status === BillingNotificationOutbox::STATUS_QUEUED;
                $isRetryable = $outbox->status === BillingNotificationOutbox::STATUS_FAILED
                    && $outbox->attempts < $outbox->max_attempts
                    && ($outbox->next_attempt_at === null || $outbox->next_attempt_at->lessThanOrEqualTo($now));
                $isStaleProcessing = $outbox->status === BillingNotificationOutbox::STATUS_PROCESSING
                    && ($outbox->last_attempt_at ?? $outbox->updated_at)?->lessThanOrEqualTo($now->subMinutes(10));

                if (! $isQueued && ! $isRetryable && ! $isStaleProcessing) {
                    return null;
                }

                $outbox->update([
                    'status' => BillingNotificationOutbox::STATUS_PROCESSING,
                    'attempts' => $outbox->attempts + 1,
                    'last_attempt_at' => $now,
                ]);

                return $outbox->fresh();
            });

            if (! $item) {
                continue;
            }

            // Financial & Operational Preflight Check
            $preflight = $this->preflightGuard->shouldDispatch($item);
            if (! $preflight['dispatch']) {
                $item->update([
                    'status' => BillingNotificationOutbox::STATUS_SUPPRESSED,
                    'suppression_reason' => $preflight['reason'],
                ]);
                $stats['suppressed']++;

                continue;
            }

            // Transport Dispatch
            try {
                $result = $this->transport->send($item);
            } catch (\Throwable $e) {
                $result = [
                    'success' => false,
                    'suppressed' => false,
                    'external_id' => null,
                    'error' => $e->getMessage(),
                ];
            }

            if (! empty($result['suppressed'])) {
                $item->update([
                    'status' => BillingNotificationOutbox::STATUS_SUPPRESSED,
                    'suppression_reason' => $result['error'] ?? 'CHANNEL_DISABLED',
                    'last_error' => null,
                    'next_attempt_at' => null,
                ]);
                $stats['suppressed']++;
            } elseif (! empty($result['success'])) {
                $item->update([
                    'status' => BillingNotificationOutbox::STATUS_SENT,
                    'sent_at' => $now,
                    'last_error' => null,
                    'next_attempt_at' => null,
                ]);
                $stats['sent']++;
            } else {
                $isExhausted = $item->attempts >= $item->max_attempts;
                $delayMinutes = 5 * (2 ** ($item->attempts - 1)); // 5, 10, 20 mins

                $item->update([
                    'status' => BillingNotificationOutbox::STATUS_FAILED,
                    'last_error' => $result['error'] ?? 'Unknown transport failure',
                    'next_attempt_at' => $isExhausted ? null : $now->addMinutes($delayMinutes),
                ]);

                if ($isExhausted) {
                    $stats['exhausted']++;
                } else {
                    $stats['failed']++;
                }

                Log::warning('BILLING_NOTIFICATION_DISPATCH_FAILED', [
                    'outbox_id' => $item->id,
                    'event_type' => $item->event_type,
                    'attempt' => $item->attempts,
                    'max_attempts' => $item->max_attempts,
                    'error' => $result['error'] ?? 'Unknown error',
                ]);
            }
        }

        return $stats;
    }
}

