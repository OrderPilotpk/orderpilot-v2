<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Enums\BusinessMemberRole;
use App\Jobs\SendPaygNotification;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Email delivery state machine (plan section 3.8): pending -> sending (atomic, leased claim) -> sent | pending (retry) | failed |
 * cancelled | suppressed. EVERY transition is one guarded single-statement UPDATE; a claim-token-protected compare-and-set decides
 * every outcome, so a worker that lost its lease can never overwrite a newer state. NO database transaction is open while the
 * transport (the only external operation, the point of no return) runs. Delivery is at-least-once: a crash after the transport
 * accepted the message but before `sent` is stored can produce a duplicate on a retry (bounded by max_attempts).
 */
final class PaygNotificationDeliveryService
{
    public function __construct(private readonly PaygNoticeTransport $transport, private readonly BusinessAccessPolicy $access, private readonly WalletNoticeDetector $wallet, private readonly AccessNoticeDetector $accessNotices, private readonly MetaAllowanceNoticeDetector $metaNotices, private readonly ConnectionNoticeDetector $connectionNotices, private readonly OnboardingNoticeDetector $onboardingNotices) {}

    /**
     * The sweeper's dispatch step: queues at most `batch` jobs for due pending email deliveries of `on` events. Each dispatch is
     * recorded with a guarded UPDATE (`dispatched_at`) so two sweepers never queue the same delivery and a still-queued job is
     * not re-queued every sweep; a job lost from the queue is re-dispatched once the hold passes. The job decides everything
     * (claim, relevance, mode), so a duplicate or late job is harmless. Nothing is sent here. Returns the jobs dispatched.
     */
    public function dispatchDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        if (! NotificationMode::isOn()) {
            return 0;
        }
        $hold = $now->subSeconds((int) config('commercial_notifications.dispatch_hold_seconds'));
        $notHeld = fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', $hold);
        $ids = Delivery::query()->where('channel', 'email')->where('status', Delivery::PENDING)->where('next_attempt_at', '<=', $now)->where($notHeld)
            ->whereIn('event_id', fn ($q) => $q->select('id')->from('commercial_notification_events')->where('generation_mode', CommercialNotificationEvent::MODE_ON))
            ->when(NoticeKinds::disabled() !== [], fn ($q) => $q->whereNotIn('event_id', fn ($e) => $e->select('id')->from('commercial_notification_events')->whereIn('kind', NoticeKinds::disabled())))
            ->orderBy('next_attempt_at')->limit(max(1, (int) config('commercial_notifications.batch')))->pluck('id');
        $dispatched = 0;
        foreach ($ids as $id) {
            $marked = DB::table('commercial_notification_deliveries')->where('id', $id)->where('status', Delivery::PENDING)->where($notHeld)->update(['dispatched_at' => $now]);
            if ($marked === 1) {
                SendPaygNotification::dispatch((string) $id)->onQueue((string) config('commercial_notifications.queue'));
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /** One delivery: claim, pre-send checks (abort without any external call), the transport, then a token-protected outcome. */
    public function process(string $id, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        if (! NotificationMode::isOn()) {
            return 'mode_off';
        }

        // 1. Atomic claim (short, committed before anything else). Exactly one worker can win; `attempts` counts from the claim.
        $token = (string) Str::uuid();
        $claimed = DB::table('commercial_notification_deliveries')->where('id', $id)->where('status', Delivery::PENDING)->where('channel', 'email')
            ->where('next_attempt_at', '<=', $now)
            ->whereIn('event_id', fn ($q) => $q->select('id')->from('commercial_notification_events')->where('generation_mode', CommercialNotificationEvent::MODE_ON))
            ->update([
                'status' => Delivery::SENDING, 'claim_token' => $token, 'lease_expires_at' => $now->addSeconds((int) config('commercial_notifications.lease_seconds')),
                'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now,
            ]);
        if ($claimed !== 1) {
            return 'not_claimed';
        }

        $delivery = Delivery::query()->with('event')->findOrFail($id);

        // 2. Pre-send checks: reads only. A failed check aborts WITHOUT calling the transport (plan 3.8.7).
        $abort = $this->preSendAbort($delivery, $now);
        if ($abort !== null) {
            return $this->abort($delivery, $token, $abort[0], $abort[1], $now);
        }

        // 3. The point of no return. No transaction is open here.
        $recipient = User::query()->findOrFail($delivery->recipient_user_id);
        $business = Business::withoutGlobalScopes()->findOrFail($delivery->event->business_id);
        try {
            $this->transport->send($delivery, $delivery->event, $recipient, (string) $business->name);
        } catch (Throwable $e) {
            return $this->failedAttempt($delivery, $token, $e, $now);
        }

        // 4. Outcome, token-protected: 0 rows means the lease was lost and a newer owner decides (the email may be a duplicate).
        return $this->cas($id, $token, ['status' => Delivery::SENT, 'sent_at' => $now, 'last_error' => null]) === 1 ? 'sent' : 'lease_lost';
    }

    /** Leases that expired (worker crash/hang): back to pending, or failed when the attempts are used up. Idempotent. */
    public function recoverExpiredLeases(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $max = (int) config('commercial_notifications.max_attempts');
        $expired = fn () => DB::table('commercial_notification_deliveries')->where('status', Delivery::SENDING)->where('lease_expires_at', '<', $now);

        return $expired()->where('attempts', '>=', $max)->update(['status' => Delivery::FAILED, 'claim_token' => null, 'lease_expires_at' => null, 'last_error' => 'lease_expired_attempts_exhausted', 'updated_at' => $now])
            + $expired()->where('attempts', '<', $max)->update(['status' => Delivery::PENDING, 'claim_token' => null, 'lease_expires_at' => null, 'next_attempt_at' => $now, 'updated_at' => $now]);
    }

    /** Deliveries that ended `failed` recently (SuperAdmin alert). */
    public function failedRecently(int $hours = 24): int
    {
        return Delivery::query()->where('status', Delivery::FAILED)->where('updated_at', '>=', now()->subHours($hours))->count();
    }

    // ---- internals -----------------------------------------------------------------------------------------------------

    /** @return array{0: string, 1: string}|null [target state, reason] */
    private function preSendAbort(Delivery $delivery, CarbonImmutable $now): ?array
    {
        if (! NotificationMode::isOn()) {
            return [Delivery::PENDING, 'mode_not_on'];
        }
        // A wallet notice is sent only while its own switch is on, checked HERE (after the claim, before the transport) so a job
        // queued earlier can never send it: released like the mode check, zero transport calls, attempt refunded.
        if (! NoticeKinds::enabled($delivery->event->kind)) {
            return [Delivery::PENDING, 'notice_kind_disabled'];
        }
        if (($reason = $this->staleReason($delivery->event, $now)) !== null) {
            return [Delivery::CANCELLED, $reason];
        }
        $user = $delivery->recipient_user_id ? User::query()->find($delivery->recipient_user_id) : null;
        $member = $user ? BusinessMember::withoutGlobalScopes()->where('business_id', $delivery->event->business_id)->where('user_id', $user->id)->first() : null;
        if ($user === null || $member === null || ! $member->is_active) {
            return [Delivery::SUPPRESSED, 'recipient_inactive'];
        }
        if ($member->role !== BusinessMemberRole::OWNER) {
            return [Delivery::SUPPRESSED, 'no_longer_owner'];
        }
        if ($user->email_verified_at === null || (string) $user->email === '') {
            return [Delivery::SUPPRESSED, 'no_verified_email_at_send'];
        }
        if (! config('commercial_notifications.email_enabled')) {
            return [Delivery::SUPPRESSED, 'email_channel_not_enabled'];
        }
        // Optional kinds: a person who unsubscribed gets none, and these mails go out only in the restaurant's daytime hours.
        if (in_array($delivery->event->kind, OnboardingNoticeDetector::KINDS, true)) {
            if (\App\Models\EmailPreference::optedOut((string) $user->id, \App\Models\EmailPreference::ONBOARDING)) {
                return [Delivery::SUPPRESSED, 'unsubscribed'];
            }
            if (! OnboardingNoticeDetector::insideSendWindow($now, (string) ($delivery->event->facts['timezone'] ?? 'Asia/Karachi'))) {
                return [Delivery::PENDING, 'outside_send_window'];
            }
        }
        // Brevo told us this address bounced, blocked us, complained or unsubscribed: no more notices to it.
        if (\App\Models\EmailSuppression::blocks((string) $user->email)) {
            return [Delivery::SUPPRESSED, 'address_suppressed'];
        }
        if (in_array(config('mail.default'), ['log', 'array'], true) && ! app()->environment('testing', 'pgsql.testing')) {
            return [Delivery::SUPPRESSED, 'mailer_not_configured'];
        }

        return null;
    }

    /** Why the event no longer applies (null = still relevant). Stale notices are cancelled, never sent late. */
    public function staleReason(CommercialNotificationEvent $event, CarbonImmutable $now): ?string
    {
        $business = Business::withoutGlobalScopes()->find($event->business_id);
        // The WhatsApp connection notice is not a billing notice: it applies to every approved, active restaurant, prepaid or not.
        if ($business !== null && in_array($event->kind, ConnectionNoticeDetector::KINDS, true)) {
            return $this->connectionNotices->stillRelevant($event, $business) ? null : 'condition_cleared';
        }
        // Onboarding mails are not billing notices: they apply to every approved, active restaurant that has no order yet.
        if (in_array($event->kind, OnboardingNoticeDetector::KINDS, true)) {
            return $this->onboardingNotices->stillRelevant($event, $business, $now) ? null : 'condition_cleared';
        }
        if ($business === null || ! $this->access->isPrepaid($business) || ($business->approval_status ?? 'approved') !== 'approved' || ! $business->is_active) {
            return 'condition_cleared';
        }
        if (in_array($event->kind, TrialNoticeDetector::KINDS, true)) {
            $recorded = isset($event->facts['trial_ends_at']) ? CarbonImmutable::parse($event->facts['trial_ends_at']) : null;
            if ($recorded === null || $business->trial_ends_at === null || $business->trial_ends_at->getTimestamp() !== $recorded->getTimestamp()) {
                return 'condition_cleared';
            }

            return TrialNoticeDetector::stillRelevant($event->kind, $recorded, $now) ? null : 'stale';
        }
        if (in_array($event->kind, WalletNoticeDetector::KINDS, true)) {
            return $this->wallet->stillRelevant($event, $business, $now) ? null : 'stale';
        }
        if (in_array($event->kind, MetaAllowanceNoticeDetector::KINDS, true)) {
            return $this->metaNotices->stillRelevant($event, $business, $now) ? null : 'stale';
        }
        if (in_array($event->kind, AccessNoticeDetector::KINDS, true)) {
            return $this->accessNotices->stillRelevant($event, $business) ? null : 'stale';
        }

        return null;
    }

    private function abort(Delivery $delivery, string $token, string $state, string $reason, CarbonImmutable $now): string
    {
        if ($state === Delivery::PENDING) {
            // Mode switched off after the claim: release it, refund the attempt, look again later. Not cancelled (plan 3.7 point 4).
            $set = ['status' => Delivery::PENDING, 'attempts' => DB::raw('CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END'),
                'next_attempt_at' => $now->addSeconds((int) config('commercial_notifications.mode_recheck_seconds')), 'last_error' => $reason];
        } else {
            $set = ['status' => $state, 'suppression_reason' => $reason, 'last_error' => null];
        }
        $this->cas((string) $delivery->id, $token, $set);

        return 'aborted_'.$state;
    }

    private function failedAttempt(Delivery $delivery, string $token, Throwable $e, CarbonImmutable $now): string
    {
        $attempts = (int) $delivery->attempts;
        $error = mb_substr(preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[email]', get_class($e).': '.$e->getMessage()), 0, 240);
        Log::warning('PAYG notification delivery attempt failed.', ['delivery_id' => $delivery->id, 'attempt' => $attempts, 'error' => $error]);

        // A condition that cleared while the attempt was failing cancels instead of retrying.
        if ($this->staleReason($delivery->event, $now) !== null) {
            return $this->cas((string) $delivery->id, $token, ['status' => Delivery::CANCELLED, 'suppression_reason' => 'condition_cleared', 'last_error' => $error]) === 1 ? 'cancelled' : 'lease_lost';
        }
        if ($attempts >= (int) config('commercial_notifications.max_attempts')) {
            return $this->cas((string) $delivery->id, $token, ['status' => Delivery::FAILED, 'last_error' => $error]) === 1 ? 'failed' : 'lease_lost';
        }
        $backoff = (array) config('commercial_notifications.backoff_seconds');
        $delay = (int) ($backoff[min($attempts, count($backoff)) - 1] ?? end($backoff));

        return $this->cas((string) $delivery->id, $token, ['status' => Delivery::PENDING, 'next_attempt_at' => $now->addSeconds($delay), 'last_error' => $error]) === 1 ? 'retry' : 'lease_lost';
    }

    /** The compare-and-set every outcome goes through: only the current claim holder can change a `sending` row. */
    private function cas(string $id, string $token, array $set): int
    {
        return DB::table('commercial_notification_deliveries')->where('id', $id)->where('status', Delivery::SENDING)->where('claim_token', $token)
            ->update($set + ['claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
    }
}
