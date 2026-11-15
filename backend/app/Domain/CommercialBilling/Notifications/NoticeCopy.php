<?php

namespace App\Domain\CommercialBilling\Notifications;

use Carbon\CarbonImmutable;

/**
 * PROVISIONAL wording for the trial notices. NOT APPROVED (plan decision D2): it exists so the pipeline can be tested end to end and
 * so SuperAdmin can review what an event would say, and it is only reachable when the notification mode is `on` AND email is
 * enabled: both off by default. Replace with the approved (English + Urdu-ready) copy before any activation.
 *
 * Accuracy rules (kept even while provisional): the wallet decides ONLY whether NEW PAID WHATSAPP AI ORDERS are admitted (the
 * admission floor); it is not said to block ordering in general, and QR/web ordering is never described here. Subjects never
 * state a relative time ("in 4 days") because a notice can be delivered later than it was created: they state the date.
 */
final class NoticeCopy
{
    /** @param  array<string, mixed>  $facts */
    public static function subject(string $kind, array $facts = []): string
    {
        return match ($kind) {
            TrialNoticeDetector::ENDED => 'Your OrderPilot free trial has ended',
            TrialNoticeDetector::D4, TrialNoticeDetector::D2 => ($date = self::endDate($facts)) !== ''
                ? "Your OrderPilot free trial ends on {$date}"
                : 'Your OrderPilot free trial is ending',
            default => 'OrderPilot billing notice',
        };
    }

    /** @param  array<string, mixed>  $facts */
    public static function body(string $kind, array $facts, string $businessName): string
    {
        $ends = self::endMoment($facts);
        $head = $kind === TrialNoticeDetector::ENDED
            ? "The free trial of {$businessName} ended on {$ends}."
            : "The free trial of {$businessName} ends on {$ends}.";
        $wallet = ($facts['needs_top_up'] ?? null) === true
            ? "\n\nAfter the trial, new paid WhatsApp AI orders need available wallet funds, and when this notice was prepared the wallet did not yet have enough. You can add funds from Billing."
            : '';

        return $head.$wallet."\n\nThis notice is about paid WhatsApp AI orders only. It does not describe QR or web ordering; Billing shows your current status.";
    }

    /** @param  array<string, mixed>  $facts */
    private static function endMoment(array $facts): string
    {
        return self::format($facts, 'j M Y, g:i a T');
    }

    /** @param  array<string, mixed>  $facts */
    private static function endDate(array $facts): string
    {
        return self::format($facts, 'j M Y');
    }

    /** @param  array<string, mixed>  $facts */
    private static function format(array $facts, string $format): string
    {
        return isset($facts['trial_ends_at'])
            ? CarbonImmutable::parse($facts['trial_ends_at'])->setTimezone((string) ($facts['timezone'] ?? 'UTC'))->format($format)
            : '';
    }
}
