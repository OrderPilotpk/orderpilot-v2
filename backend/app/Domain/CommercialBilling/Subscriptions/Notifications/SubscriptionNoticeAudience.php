<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Notifications\RecipientSnapshotBuilder;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Enums\BusinessMemberRole;
use App\Models\BusinessMember;

/**
 * Who a monthly notice is for. Customer notices go to the business's active owners and managers (tenant-scoped: only members of the
 * event's own business); the payment-submitted queue notice goes to SuperAdmin only (one platform-level recipient key, no user ids).
 * Returns the same recipient-snapshot shape the PAYG outbox uses. No e-mail address or other PII is stored: only user ids.
 */
final class SubscriptionNoticeAudience
{
    public const CUSTOMER = 'owner_manager';

    public const SUPERADMIN = 'superadmin';

    public const SUPERADMIN_KEY = 'platform:superadmin';

    public static function forKind(string $kind): string
    {
        return in_array($kind, [E::PAYMENT_SUBMITTED, E::MODEL_TRANSITION_BLOCKED], true) ? self::SUPERADMIN : self::CUSTOMER;
    }

    /** @return array{version: int, resolved_at: string, recipients: list<array<string, mixed>>} */
    public static function snapshot(string $businessId, string $kind): array
    {
        $recipients = [];
        if (self::forKind($kind) === self::SUPERADMIN) {
            $recipients[] = ['channel' => 'email', 'recipient_key' => self::SUPERADMIN_KEY, 'user_id' => null, 'initial_status' => 'pending'];
        } else {
            $members = BusinessMember::withoutGlobalScopes()->where('business_id', $businessId)->where('is_active', true)
                ->whereIn('role', [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value])->with('user')->get()
                ->filter(fn ($m) => $m->user !== null)->sortBy('user_id');
            foreach ($members as $member) {
                $verified = $member->user->email_verified_at !== null && (string) $member->user->email !== '';
                $recipients[] = ['channel' => 'email', 'recipient_key' => 'user:'.$member->user_id, 'user_id' => (string) $member->user_id,
                    'initial_status' => $verified ? 'pending' : 'suppressed'] + ($verified ? [] : ['reason' => 'no_verified_email']);
            }
            if ($recipients === []) {
                $recipients[] = ['channel' => 'email', 'recipient_key' => 'no_recipient', 'user_id' => null, 'initial_status' => 'suppressed', 'reason' => 'no_owner_or_manager'];
            }
        }

        return ['version' => RecipientSnapshotBuilder::VERSION, 'resolved_at' => now()->utc()->toIso8601String(), 'recipients' => $recipients];
    }
}
