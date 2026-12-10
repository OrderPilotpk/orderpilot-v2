<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Enums\BusinessMemberRole;
use App\Mail\SubscriptionNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent;
use App\Models\EmailSuppression;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends recorded monthly notices through the application's mailer. Everything is switched off by default and each switch is checked
 * again for every delivery: notices_mode = on, the e-mail channel switch, approved copy for the kind, a configured mailer and a still
 * true fact (SubscriptionNoticeDeliveryGate). A delivery is claimed with one guarded UPDATE (pending -> sending) before the mailer is
 * called, so two workers never send the same one; an unapproved kind is never even claimed. Monthly deliveries keep `next_attempt_at`
 * null, so the PAYG dispatcher can never pick them. Delivery is at-least-once (a crash after the mailer accepted the message can repeat
 * it once; the Message-ID is stable per delivery). Nothing here reads or writes invoices, payments or periods beyond reading the
 * invoice's own payment instructions.
 */
final class SubscriptionNoticeDeliveryService
{
    public function __construct(private readonly SubscriptionNoticeDeliveryGate $gate, private readonly SubscriptionNoticeRecorder $recorder) {}

    public static function enabled(): bool
    {
        return SubscriptionNoticeMode::deliveryRequested() && (bool) config('commercial_billing.notices.email_enabled');
    }

    /** @return array{sent: int, failed: int, retried: int, suppressed: int, skipped: int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stats = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'suppressed' => 0, 'skipped' => 0];
        if (! self::enabled()) {
            return $stats;
        }
        $kinds = array_values(array_filter(NoticeCopyRegistry::kinds(), fn (string $k) => NoticeCopyRegistry::isApproved($k, 'en') && NoticeCopyRegistry::isApproved($k, 'ur')));
        if ($kinds === []) {
            return $stats;
        }
        $retryAfter = $now->subMinutes(max(1, (int) config('commercial_billing.notices.retry_minutes')));
        $ids = Delivery::query()->where('channel', 'email')->where('status', Delivery::PENDING)->whereNull('next_attempt_at')
            ->where(fn ($q) => $q->where('attempts', 0)->orWhere('updated_at', '<=', $retryAfter))
            ->whereIn('event_id', fn ($q) => $q->select('id')->from('commercial_notification_events')->where('generation_mode', CommercialNotificationEvent::MODE_ON)->whereIn('kind', $kinds))
            ->orderBy('created_at')->limit(max(1, (int) config('commercial_billing.notices.batch')))->pluck('id');
        foreach ($ids as $id) {
            $stats[$this->process((string) $id, $now)]++;
        }

        return $stats;
    }

    /** @return 'sent'|'failed'|'retried'|'suppressed'|'skipped' */
    public function process(string $id, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        $token = (string) Str::uuid();
        $claimed = DB::table('commercial_notification_deliveries')->where('id', $id)->where('status', Delivery::PENDING)->where('channel', 'email')->whereNull('next_attempt_at')
            ->update(['status' => Delivery::SENDING, 'claim_token' => $token, 'lease_expires_at' => $now->addMinutes(10), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now]);
        if ($claimed !== 1) {
            return 'skipped';
        }
        $delivery = Delivery::query()->with('event')->findOrFail($id);
        $event = $delivery->event;

        $recipients = $this->recipients($delivery);
        if ($recipients === null) {
            return $this->settle($id, $token, Delivery::SUPPRESSED, 'recipient_not_eligible', $now);
        }
        $business = Business::withoutGlobalScopes()->find($event->business_id);
        if ($business === null) {
            return $this->settle($id, $token, Delivery::SUPPRESSED, 'business_missing', $now);
        }
        $locale = SubscriptionNoticeLocale::forBusiness($business);
        try {
            $prepared = $this->gate->prepare($delivery, $locale, $now);
        } catch (NoticeNotDeliverable $e) {
            // Not approved / switched off: nothing was sent and the attempt is given back. A stale fact is final.
            return in_array($e->getMessage(), ['copy_missing', 'copy_not_approved', 'mode_not_on', 'recorded_without_delivery'], true)
                ? $this->release($id, $token, $now)
                : $this->settle($id, $token, Delivery::SUPPRESSED, $e->getMessage(), $now);
        }
        if (in_array(config('mail.default'), ['log', 'array'], true) && ! app()->environment('testing', 'pgsql.testing')) {
            return $this->release($id, $token, $now);
        }

        try {
            Mail::to($recipients)->send(new SubscriptionNoticeMail($prepared, (string) $business->name, (string) $delivery->id, $this->accounts($event)));
        } catch (Throwable $e) {
            $max = max(1, (int) config('commercial_billing.notices.max_attempts'));
            $exhausted = (int) $delivery->attempts >= $max;
            $this->cas($id, $token, ['status' => $exhausted ? Delivery::FAILED : Delivery::PENDING, 'last_error' => mb_substr($e::class, 0, 120), 'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => $now]);

            return $exhausted ? 'failed' : 'retried';
        }
        $this->cas($id, $token, ['status' => Delivery::SENT, 'sent_at' => $now, 'last_error' => null, 'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => $now]);

        return 'sent';
    }

    /** @return list<string>|null e-mail addresses, null when nobody may receive it (the delivery is then suppressed) */
    private function recipients(Delivery $delivery): ?array
    {
        $emails = [];
        if ($delivery->recipient_key === SubscriptionNoticeAudience::SUPERADMIN_KEY) {
            $emails = User::query()->where('is_superadmin', true)->whereNotNull('email_verified_at')->pluck('email')->all();
        } elseif ($delivery->recipient_user_id !== null) {
            $user = User::query()->find($delivery->recipient_user_id);
            $member = $user ? BusinessMember::withoutGlobalScopes()->where('business_id', $delivery->event->business_id)->where('user_id', $user->id)->first() : null;
            $allowed = $member !== null && $member->is_active && in_array($member->role, [BusinessMemberRole::OWNER, BusinessMemberRole::MANAGER], true);
            if ($allowed && $user->email_verified_at !== null && (string) $user->email !== '') {
                $emails = [(string) $user->email];
            }
        }
        $emails = array_values(array_filter($emails, fn ($e) => ! EmailSuppression::blocks((string) $e)));

        return $emails === [] ? null : $emails;
    }

    /** The payment details an invoice carried when it was issued; only invoice notices print them. @return list<array<string, mixed>>|null */
    private function accounts(CommercialNotificationEvent $event): ?array
    {
        if (! in_array($event->kind, [E::INVOICE_ISSUED, E::INVOICE_DUE_REMINDER], true)) {
            return null;
        }
        $invoice = SubscriptionInvoice::withoutGlobalScopes()->where('business_id', $event->business_id)->whereKey((string) ($event->facts['entity_id'] ?? ''))->first();

        return $invoice === null ? [] : array_values((array) ($invoice->receiving_accounts_snapshot ?? []));
    }

    private function settle(string $id, string $token, string $status, string $reason, CarbonImmutable $now): string
    {
        $this->cas($id, $token, ['status' => $status, 'suppression_reason' => $reason, 'claim_token' => null, 'lease_expires_at' => null, 'next_attempt_at' => null, 'updated_at' => $now]);

        return 'suppressed';
    }

    private function release(string $id, string $token, CarbonImmutable $now): string
    {
        $this->cas($id, $token, ['status' => Delivery::PENDING, 'attempts' => DB::raw('attempts - 1'), 'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => $now]);

        return 'skipped';
    }

    /** Token-protected: 0 rows means the lease was lost and a newer owner decides. */
    private function cas(string $id, string $token, array $changes): int
    {
        return DB::table('commercial_notification_deliveries')->where('id', $id)->where('claim_token', $token)->where('status', Delivery::SENDING)->update($changes);
    }
}
