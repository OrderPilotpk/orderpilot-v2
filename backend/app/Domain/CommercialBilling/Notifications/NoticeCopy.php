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
        if (in_array($kind, OnboardingNoticeDetector::KINDS, true)) {
            return self::t(match ($kind) {
                OnboardingNoticeDetector::WELCOME => 'subject_onboarding_welcome',
                OnboardingNoticeDetector::NEXT_STEP => ($facts['step'] ?? 'menu') === 'whatsapp' ? 'subject_onboarding_next_whatsapp' : 'subject_onboarding_next_menu',
                OnboardingNoticeDetector::SHARE_LINK => 'subject_onboarding_share_link',
                default => 'subject_onboarding_checkin',
            });
        }
        if (in_array($kind, ConnectionNoticeDetector::KINDS, true)) {
            return self::t('subject_whatsapp_disconnected');
        }
        if (in_array($kind, MetaAllowanceNoticeDetector::KINDS, true)) {
            return self::t($kind === MetaAllowanceNoticeDetector::A100 ? 'subject_meta_100' : 'subject_meta_80');
        }
        if (in_array($kind, AccessNoticeDetector::KINDS, true)) {
            return self::t(match ($kind) {
                AccessNoticeDetector::GRACE => 'subject_access_grace',
                AccessNoticeDetector::PAUSED => 'subject_access_paused',
                default => 'subject_access_recovered',
            });
        }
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
        if (in_array($kind, OnboardingNoticeDetector::KINDS, true)) {
            return implode("

", match ($kind) {
                OnboardingNoticeDetector::WELCOME => [self::t('onboarding_welcome_1', ['business' => $businessName]), self::t('onboarding_welcome_2')],
                OnboardingNoticeDetector::NEXT_STEP => [self::t(($facts['step'] ?? 'menu') === 'whatsapp' ? 'onboarding_next_whatsapp' : 'onboarding_next_menu', ['business' => $businessName])],
                OnboardingNoticeDetector::SHARE_LINK => [self::t('onboarding_share_link')],
                default => [self::t('onboarding_checkin_1', ['business' => $businessName]), self::t('onboarding_checkin_2')],
            });
        }
        if (in_array($kind, ConnectionNoticeDetector::KINDS, true)) {
            $at = isset($facts['disconnected_at'])
                ? CarbonImmutable::parse($facts['disconnected_at'])->setTimezone((string) ($facts['timezone'] ?? 'UTC'))->format('j M Y, g:i a T')
                : '';

            return implode("\n\n", [
                $at === '' ? self::t('whatsapp_disconnected_no_time', ['business' => $businessName]) : self::t('whatsapp_disconnected', ['business' => $businessName, 'at' => $at]),
                self::t('whatsapp_disconnected_effect'),
                self::t('whatsapp_disconnected_action'),
            ]);
        }
        if (in_array($kind, MetaAllowanceNoticeDetector::KINDS, true)) {
            $params = ['count' => (string) ($facts['observed_service_messages'] ?? ''), 'allowance' => (string) ($facts['allowance'] ?? '')];

            return self::t($kind === MetaAllowanceNoticeDetector::A100 ? 'meta_100' : 'meta_80', $params)."\n\n".self::t('meta_scope');
        }
        if (in_array($kind, AccessNoticeDetector::KINDS, true)) {
            return self::accessBody($kind, $facts);
        }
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

    /**
     * The few facts worth a small table in the e-mail (label => value). Only the notices with an exact date have one; the rest read
     * better as sentences, so they return an empty list.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, string>
     */
    public static function detailRows(string $kind, array $facts, string $businessName): array
    {
        if ($kind === OnboardingNoticeDetector::WELCOME) {
            return [
                'Add your menu' => self::t(($facts['menu_done'] ?? false) ? 'onboarding_step_done' : 'onboarding_step_todo'),
                'Connect WhatsApp' => self::t(($facts['whatsapp_done'] ?? false) ? 'onboarding_step_done' : 'onboarding_step_todo'),
                'Share your store link' => self::t('onboarding_step_todo'),
            ];
        }
        $zone = (string) ($facts['timezone'] ?? 'UTC');
        if (in_array($kind, TrialNoticeDetector::KINDS, true) && self::ends($facts) !== '') {
            return ['Restaurant' => $businessName, $kind === TrialNoticeDetector::ENDED ? 'Trial ended' : 'Trial ends' => self::ends($facts)];
        }
        if (in_array($kind, ConnectionNoticeDetector::KINDS, true) && isset($facts['disconnected_at'])) {
            return ['Restaurant' => $businessName, 'Disconnected' => CarbonImmutable::parse($facts['disconnected_at'])->setTimezone($zone)->format('j M Y, g:i a T')];
        }

        return [];
    }

    /** @param  array<string, mixed>  $facts */
    private static function accessBody(string $kind, array $facts): string
    {
        $enforce = ($facts['policy_mode'] ?? null) === 'enforce';
        $ends = isset($facts['grace_ends_at'])
            ? CarbonImmutable::parse($facts['grace_ends_at'])->setTimezone((string) ($facts['timezone'] ?? 'UTC'))->format('j M Y, g:i a T')
            : '';
        $parts = [match (true) {
            $kind === AccessNoticeDetector::RECOVERED => self::t('access_recovered'),
            $kind === AccessNoticeDetector::GRACE && ! $enforce => self::t('access_grace_observe'),
            $kind === AccessNoticeDetector::GRACE && $ends === '' => self::t('access_grace_enforce_no_end'),
            $kind === AccessNoticeDetector::GRACE => self::t('access_grace_enforce', ['ends' => $ends]),
            $enforce => self::t('access_paused_enforce'),
            default => self::t('access_paused_observe'),
        }];
        if ($enforce) {
            if ($kind === AccessNoticeDetector::RECOVERED) {
                $parts[] = self::t('access_recovered_enforce');
            } else {
                $closed = array_map(fn (string $c) => self::t('access_channel_'.$c), (array) ($facts['closed_channels'] ?? []));
                $parts[] = $closed === [] ? self::t('access_channels_none') : self::t('access_channels_closed', ['channels' => implode(', ', $closed)]);
            }
        }
        $parts[] = self::t('access_scope');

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

    public static function onboardingNote(): string
    {
        return self::t('onboarding_unsubscribe');
    }

    /** @param  array<string, string>  $replace */
    private static function t(string $key, array $replace = []): string
    {
        return (string) trans('payg_notices.'.$key, $replace, self::LOCALE);
    }
}
