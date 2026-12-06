<?php

namespace App\Domain\Notifications;

use App\Mail\SecurityNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Security notices: the person whose password changed, and the owners of a restaurant whose WhatsApp was disconnected from the dashboard.
 * Switched off by default (commercial_notifications.security.enabled) and only while the e-mail channel is on. It runs after the change
 * is saved and can never undo or delay it: every failure here is logged and swallowed. Never sent to an unverified or suppressed address.
 */
final class SecurityNotifier
{
    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.security.enabled') && (bool) config('commercial_notifications.email_enabled');
    }

    public function passwordChanged(User $user): void
    {
        try {
            if (! self::enabled() || ! $this->reachable($user)) {
                return;
            }
            Mail::to($user->email)->queue(new SecurityNoticeMail(SecurityNoticeMail::PASSWORD_CHANGED, (string) $user->email, (string) $user->name, self::when('Asia/Karachi')));
        } catch (Throwable $e) {
            Log::warning('Password-changed e-mail could not be queued', ['user_id' => (string) $user->id, 'error' => get_class($e)]);
        }
    }

    public function whatsappDisconnected(Business $business, ?User $actor): void
    {
        try {
            if (! self::enabled()) {
                return;
            }
            $when = self::when((string) ($business->timezone ?: 'Asia/Karachi'));
            $owners = BusinessMember::withoutGlobalScopes()->where('business_id', $business->id)->where('role', 'owner')->where('is_active', true)
                ->with('user')->get()->map(fn ($m) => $m->user)->filter(fn ($u) => $u !== null && $this->reachable($u))->unique('id');
            foreach ($owners as $owner) {
                Mail::to($owner->email)->queue(new SecurityNoticeMail(
                    SecurityNoticeMail::WHATSAPP_DISCONNECTED, (string) $owner->email, (string) $owner->name, $when, (string) $business->name, $actor?->name,
                ));
            }
        } catch (Throwable $e) {
            Log::warning('WhatsApp-disconnected e-mail could not be queued', ['business_id' => (string) $business->id, 'error' => get_class($e)]);
        }
    }

    private function reachable(User $user): bool
    {
        return $user->email_verified_at !== null && (string) $user->email !== '' && ! EmailSuppression::blocks((string) $user->email);
    }

    private static function when(string $timezone): string
    {
        return now($timezone)->format('j M Y, g:i a T');
    }
}
