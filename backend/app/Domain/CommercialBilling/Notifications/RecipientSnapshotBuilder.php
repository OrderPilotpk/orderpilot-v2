<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Models\BusinessMember;

/**
 * Builds the complete ORIGINAL recipient plan of a new event (plan section 3.2.3): identities and initial decisions only — user
 * ids, deterministic recipient keys, an initial status and a reason code. No email address or other PII is stored; the address is
 * re-read from the recorded user at send time. Reads only.
 */
final class RecipientSnapshotBuilder
{
    public const VERSION = 1;

    /** @return array{version: int, resolved_at: string, recipients: list<array<string, mixed>>} */
    public function build(string $businessId, ?string $kind = null): array
    {
        $emailAllowed = (bool) config('commercial_notifications.email_enabled');
        $owners = BusinessMember::withoutGlobalScopes()->where('business_id', $businessId)->where('role', 'owner')->where('is_active', true)
            ->with('user')->get()->filter(fn ($m) => $m->user !== null)->sortBy('user_id');

        $recipients = [];
        foreach ($owners as $member) {
            $verified = $member->user->email_verified_at !== null && (string) $member->user->email !== '';
            [$status, $reason] = match (true) {
                ! $emailAllowed => ['suppressed', 'email_channel_not_enabled'],
                ! $verified => ['suppressed', 'no_verified_email'],
                default => ['pending', null],
            };
            $recipients[] = ['channel' => 'email', 'recipient_key' => 'user:'.$member->user_id, 'user_id' => (string) $member->user_id, 'initial_status' => $status] + ($reason ? ['reason' => $reason] : []);
        }
        if ($owners->isEmpty()) {
            $recipients[] = ['channel' => 'email', 'recipient_key' => 'no_recipient', 'user_id' => null, 'initial_status' => 'suppressed', 'reason' => 'no_owner'];
        }
        // The restaurant in-app inbox: one business-level item (who may read it is decided at read time, by role).
        if (! in_array($kind, OnboardingNoticeDetector::KINDS, true)) {
            $recipients[] = ['channel' => 'in_app', 'recipient_key' => 'business', 'user_id' => null, 'initial_status' => 'sent'];
        }

        return ['version' => self::VERSION, 'resolved_at' => now()->utc()->toIso8601String(), 'recipients' => array_values($recipients)];
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return list<array<string, mixed>> valid, unique recipients; throws on a corrupt snapshot
     */
    public static function validated(?array $snapshot): array
    {
        $recipients = $snapshot['recipients'] ?? null;
        if (($snapshot['version'] ?? null) !== self::VERSION || ! is_array($recipients) || $recipients === []) {
            throw new \UnexpectedValueException('COMMERCIAL_NOTIFICATION_SNAPSHOT_CORRUPT: the event has no valid recipient snapshot.');
        }
        $seen = [];
        foreach ($recipients as $r) {
            $key = ($r['channel'] ?? '').'|'.($r['recipient_key'] ?? '');
            if (! in_array($r['channel'] ?? null, ['email', 'in_app'], true) || ($r['recipient_key'] ?? '') === '' || isset($seen[$key])
                || ! in_array($r['initial_status'] ?? null, ['pending', 'suppressed', 'sent'], true)) {
                throw new \UnexpectedValueException('COMMERCIAL_NOTIFICATION_SNAPSHOT_CORRUPT: invalid or duplicate recipient entry.');
            }
            $seen[$key] = true;
        }

        return array_values($recipients);
    }
}
