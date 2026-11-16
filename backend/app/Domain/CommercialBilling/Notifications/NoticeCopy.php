<?php

namespace App\Domain\CommercialBilling\Notifications;

use Carbon\CarbonImmutable;

/**
 * APPROVED wording for the trial notices (decision D2), rendered from lang/en/payg_notices.php. The keys are translation-ready, but
 * translation is NOT active: the application has no restaurant/recipient locale selector, so the locale is fixed to English. Urdu
 * activation needs a future locale-selection change and approved Urdu text. Rules: exact expiry date and time in the restaurant's time zone (never "in N days": a notice can be delivered
 * later than it was created); the wallet statement is limited to NEW PAID WHATSAPP AI ORDERS, is dated ("when this notice was
 * prepared") and is omitted when the funded state is unknown; QR/web ordering is never described; no rate, charge or grace period.
 * Email stays disabled (decision D13) regardless of this wording.
 */
final class NoticeCopy
{
    private const LOCALE = 'en';

    /** 'funded' (minimum admission check passed) | 'unfunded' (not passed) | 'unknown', from the recorded facts. */
    public static function walletState(array $facts): string
    {
        return match ($facts['needs_top_up'] ?? null) {
            true => 'unfunded',
            false => 'funded',
            default => 'unknown',
        };
    }

    /** @param  array<string, mixed>  $facts */
    public static function subject(string $kind, array $facts = []): string
    {
        if (in_array($kind, WalletNoticeDetector::KINDS, true)) {
            return match (true) {
                $kind === WalletNoticeDetector::INSUFFICIENT => self::t('subject_wallet_insufficient'),
                isset($facts['includes_thresholds']) => self::t('subject_wallet_spent_combined', ['percent' => (string) max($facts['includes_thresholds'])]),
                default => self::t('subject_wallet_spent', ['percent' => (string) ($facts['threshold_percent'] ?? '')]),
            };
        }

        $ends = self::ends($facts);
        if ($ends === '' || ! in_array($kind, TrialNoticeDetector::KINDS, true)) {
            return self::t('subject_fallback');
        }

        return self::t($kind === TrialNoticeDetector::ENDED ? 'subject_ended' : 'subject_ending', ['ends' => $ends]);
    }

    /** @param  array<string, mixed>  $facts */
    public static function body(string $kind, array $facts, string $businessName): string
    {
        if (in_array($kind, WalletNoticeDetector::KINDS, true)) {
            $text = match (true) {
                $kind === WalletNoticeDetector::INSUFFICIENT => self::t('wallet_insufficient'),
                isset($facts['includes_thresholds']) => self::t('wallet_spent_combined', ['percent' => (string) max($facts['includes_thresholds']), 'date' => self::creditDate($facts)]),
                default => self::t('wallet_spent', ['percent' => (string) ($facts['threshold_percent'] ?? ''), 'date' => self::creditDate($facts)]),
            };

            return $text."\n\n".self::t('scope');
        }

        $parts = [self::t($kind === TrialNoticeDetector::ENDED ? 'intro_ended' : 'intro_ending', ['business' => $businessName, 'ends' => self::ends($facts)])];
        $state = self::walletState($facts);
        if ($state !== 'unknown') {
            $parts[] = self::t($state === 'unfunded' ? 'wallet_unfunded' : 'wallet_funded');
        }
        $parts[] = self::t('scope');

        return implode("\n\n", $parts);
    }

    /** @param  array<string, mixed>  $facts */
    private static function creditDate(array $facts): string
    {
        return isset($facts['cycle_credit_at'])
            ? CarbonImmutable::parse($facts['cycle_credit_at'])->setTimezone((string) ($facts['timezone'] ?? 'UTC'))->format('j M Y')
            : '';
    }

    /** The exact expiry instant in the restaurant's time zone, e.g. "15 Dec 2026, 2:00 pm PKT". */
    private static function ends(array $facts): string
    {
        if (! isset($facts['trial_ends_at'])) {
            return '';
        }

        return CarbonImmutable::parse($facts['trial_ends_at'])->setTimezone((string) ($facts['timezone'] ?? 'UTC'))->format('j M Y, g:i a T');
    }

    /** @param  array<string, string>  $replace */
    private static function t(string $key, array $replace = []): string
    {
        return (string) trans('payg_notices.'.$key, $replace, self::LOCALE);
    }
}
