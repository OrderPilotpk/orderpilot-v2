<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\CommercialNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One scheduled pass: detect (trial notices), record (atomic event + deliveries), repair incomplete deliveries from saved
 * snapshots, recover expired leases and deliver due emails. A no-op in mode `off`. Detectors only read; a failure for one
 * restaurant is logged and never stops the others or touches money, orders or the AI.
 */
final class PaygNotificationProcessor
{
    public function __construct(
        private readonly TrialNoticeDetector $trial,
        private readonly PaygNotificationRecorder $recorder,
        private readonly PaygNotificationDeliveryService $delivery,
        private readonly WalletNoticeDetector $wallet,
        private readonly AccessNoticeDetector $access,
        private readonly MetaAllowanceNoticeDetector $meta,
        private readonly ConnectionNoticeDetector $connection,
        private readonly OnboardingNoticeDetector $onboarding,
    ) {}

    /** @return array<string, mixed> */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $mode = NotificationMode::current();
        $stats = ['mode' => $mode, 'businesses' => 0, 'events' => 0, 'failed_businesses' => 0, 'repaired_deliveries' => 0, 'corrupt_events' => 0, 'leases_recovered' => 0, 'dispatched' => 0, 'wallet_events' => 0, 'ledger_order_unresolved' => 0, 'access_events' => 0, 'meta_events' => 0, 'connection_events' => 0, 'onboarding_events' => 0];
        if ($mode === 'off') {
            return $stats;
        }

        $cfg = (array) config('commercial_notifications.trial');
        Business::withoutGlobalScopes()->whereNotNull('trial_ends_at')
            ->whereBetween('trial_ends_at', [$now->subHours((int) $cfg['ended_relevant_hours']), $now->addHours((int) $cfg['d4_hours'])])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('business_billing_modes as m')->whereColumn('m.business_id', 'businesses.id')->where('m.mode', BusinessBillingMode::MODE_PREPAID))
            ->chunkById(100, function ($businesses) use (&$stats, $now): void {
                foreach ($businesses as $business) {
                    $stats['businesses']++;
                    try {
                        if (($draft = $this->trial->detect($business, $now)) !== null && $this->recorder->record($draft) !== null) {
                            $stats['events']++;
                        }
                    } catch (Throwable $e) {
                        $stats['failed_businesses']++;
                        Log::error('PAYG notification detection failed for a restaurant.', ['business_id' => $business->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                    }
                }
            });

        // T34 wallet notices (read-only detection of the ledger; a failure for one restaurant never reaches money, orders or the AI).
        if (WalletNoticeDetector::enabled()) {
            Business::withoutGlobalScopes()->where('approval_status', 'approved')->where('is_active', true)
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('business_billing_modes as m')->whereColumn('m.business_id', 'businesses.id')->where('m.mode', BusinessBillingMode::MODE_PREPAID))
                ->chunkById(100, function ($businesses) use (&$stats, $now): void {
                    foreach ($businesses as $business) {
                        try {
                            foreach ($this->wallet->detect($business, $now) as $draft) {
                                if ($this->recorder->record($draft) !== null) {
                                    $stats['wallet_events']++;
                                }
                            }
                        } catch (LedgerOrderUnresolved $e) {
                            // Fail closed and report: the ledger order is not provable, so nothing is recorded for this restaurant.
                            $stats['ledger_order_unresolved']++;
                            Log::error('PAYG wallet notification skipped: the wallet ledger order is unresolved.', ['business_id' => $business->id, 'reason' => mb_substr($e->getMessage(), 0, 200)]);
                        } catch (Throwable $e) {
                            $stats['failed_businesses']++;
                            Log::error('PAYG wallet notification detection failed for a restaurant.', ['business_id' => $business->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                        }
                    }
                });
        }

        // Access lifecycle notices: one event per immutable lifecycle transition (read-only; a failure never reaches money, orders or the AI).
        if (AccessNoticeDetector::enabled()) {
            try {
                foreach ($this->access->detect($now) as $draft) {
                    if ($this->recorder->record($draft) !== null) {
                        $stats['access_events']++;
                    }
                }
            } catch (Throwable $e) {
                $stats['failed_businesses']++;
                Log::error('PAYG access notification detection failed.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        // Meta allowance notices: customer events only for a fully proven restaurant_direct period; everything else is internal or a gap.
        if (MetaAllowanceNoticeDetector::enabled()) {
            try {
                $meta = $this->meta->detect($now);
                // Share the SuperAdmin diagnostics with the alert service for a few minutes so it does not repeat this scan.
                Cache::put(MetaAllowanceNoticeDetector::DIAGNOSTICS_CACHE_KEY, ['internal' => $meta['internal'], 'gaps' => $meta['gaps']], now()->addMinutes(15));
                foreach ($meta['drafts'] as $draft) {
                    if ($this->recorder->record($draft) !== null) {
                        $stats['meta_events']++;
                    }
                }
            } catch (Throwable $e) {
                $stats['failed_businesses']++;
                Log::error('PAYG Meta allowance notification detection failed.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        // WhatsApp connection notices (email only): one event per disconnect episode, read-only.
        if (ConnectionNoticeDetector::enabled()) {
            try {
                foreach ($this->connection->detect($now) as $draft) {
                    if ($this->recorder->record($draft) !== null) {
                        $stats['connection_events']++;
                    }
                }
            } catch (Throwable $e) {
                $stats['failed_businesses']++;
                Log::error('WhatsApp connection notification detection failed.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        // Onboarding e-mails (optional kinds): one event per approval and kind, read-only.
        if (OnboardingNoticeDetector::enabled()) {
            try {
                foreach ($this->onboarding->detect($now) as $draft) {
                    if ($this->recorder->record($draft) !== null) {
                        $stats['onboarding_events']++;
                    }
                }
            } catch (Throwable $e) {
                $stats['failed_businesses']++;
                Log::error('Onboarding notification detection failed.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        if ($mode === 'on') {
            // Completeness check (defensive): re-create a missing delivery from the event's SAVED snapshot, never from today's members.
            // EVERY event in the window is visited (keyset-chunked by id): a newer event can never starve behind older ones.
            CommercialNotificationEvent::query()->where('generation_mode', CommercialNotificationEvent::MODE_ON)
                ->where('created_at', '>=', $now->subDays((int) config('commercial_notifications.completeness_days')))
                ->chunkById(max(1, (int) config('commercial_notifications.completeness_chunk')), function ($events) use (&$stats): void {
                    foreach ($events as $event) {
                        try {
                            $stats['repaired_deliveries'] += $this->recorder->createDeliveries($event);
                        } catch (\UnexpectedValueException) {
                            $stats['corrupt_events']++;   // a corrupt snapshot is never repaired and never replaced by current members
                            Log::error('PAYG notification event has a corrupt recipient snapshot.', ['event_id' => $event->id]);
                        }
                    }
                });
            $stats['leases_recovered'] = $this->delivery->recoverExpiredLeases($now);
            $stats['dispatched'] = $this->delivery->dispatchDue($now);
        }

        return $stats;
    }
}
