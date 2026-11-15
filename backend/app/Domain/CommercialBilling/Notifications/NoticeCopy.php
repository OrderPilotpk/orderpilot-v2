<?php

namespace App\Domain\CommercialBilling\Notifications;

use Carbon\CarbonImmutable;

/**
 * PLACEHOLDER wording for the trial notices. NOT APPROVED (plan decision D2): it exists so the pipeline can be tested end to end and
 * so SuperAdmin can review what an event would say, and it is only reachable when the notification mode is `on` AND email is
 * enabled — both off by default. Facts only: no rate, price, grace length or promise that is not already shown in the billing hub.
 * Replace with the approved (English + Urdu-ready) copy before any activation.
 */
final class NoticeCopy
{
    public static function subject(string $kind): string
    {
        return match ($kind) {
            TrialNoticeDetector::D4 => 'Your OrderPilot free trial ends in 4 days',
            TrialNoticeDetector::D2 => 'Your OrderPilot free trial ends in 2 days',
            TrialNoticeDetector::ENDED => 'Your OrderPilot free trial has ended',
            default => 'OrderPilot billing notice',
        };
    }

    /** @param  array<string, mixed>  $facts */
    public static function body(string $kind, array $facts, string $businessName): string
    {
        $ends = isset($facts['trial_ends_at'])
            ? CarbonImmutable::parse($facts['trial_ends_at'])->setTimezone((string) ($facts['timezone'] ?? 'UTC'))->format('j M Y, g:i a T')
            : '';
        $topUp = ($facts['needs_top_up'] ?? null) === true
            ? "\n\nYour wallet does not yet have enough funds to keep taking orders after the trial. You can add funds from Billing."
            : '';

        return match ($kind) {
            TrialNoticeDetector::ENDED => "The free trial of {$businessName} ended on {$ends}.".$topUp,
            default => "The free trial of {$businessName} ends on {$ends}.".$topUp,
        };
    }
}
