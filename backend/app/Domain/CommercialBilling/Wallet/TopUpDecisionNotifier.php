<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Mail\TopUpDecisionMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\WalletTopUp;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the restaurant owners the result of a wallet top-up once SuperAdmin decided it (received, or not accepted with the reason).
 * One queued e-mail per verified, active owner, only while the e-mail channel is switched on (commercial_notifications.email_enabled).
 * It runs after the decision is committed and can never undo or delay it: every failure here is logged and swallowed.
 */
final class TopUpDecisionNotifier
{
    /** @param  'verified'|'rejected'  $decision */
    public function notify(WalletTopUp $topUp, string $decision): void
    {
        try {
            if (! (bool) config('commercial_notifications.email_enabled')) {
                return;
            }
            $business = Business::withoutGlobalScopes()->withTrashed()->find($topUp->business_id);
            if ($business === null) {
                return;
            }
            $owners = BusinessMember::withoutGlobalScopes()->where('business_id', $topUp->business_id)->where('role', 'owner')->where('is_active', true)
                ->with('user')->get()->map(fn ($m) => $m->user)
                ->filter(fn ($u) => $u !== null && $u->email_verified_at !== null && (string) $u->email !== '' && ! \App\Models\EmailSuppression::blocks((string) $u->email))->unique('id');
            foreach ($owners as $user) {
                Mail::to($user->email)->queue(new TopUpDecisionMail(
                    $decision, (string) $business->name, self::amountText((int) $topUp->amount_minor, (string) $topUp->currency),
                    (string) $topUp->reference, $decision === 'rejected' ? (string) $topUp->rejection_reason : null, (string) $user->email,
                ));
            }
        } catch (Throwable $e) {
            Log::warning('Top-up result e-mail could not be queued', ['top_up_id' => (string) $topUp->id, 'error' => get_class($e)]);
        }
    }

    /** "PKR 1,500" (whole rupees) or "PKR 1,500.50". */
    public static function amountText(int $minor, string $currency): string
    {
        $whole = intdiv($minor, 100);
        $fraction = $minor % 100;

        return trim($currency.' '.number_format($whole).($fraction !== 0 ? '.'.str_pad((string) $fraction, 2, '0', STR_PAD_LEFT) : ''));
    }
}
