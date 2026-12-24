<?php

namespace App\Domain\CommercialBilling\Notifications;

/**
 * Which notice kinds belong to which independent feature switch. Trial notices (T35) are governed by the notification mode only;
 * wallet notices (T34) additionally need COMMERCIAL_PAYG_WALLET_NOTICES_ENABLED and access lifecycle notices
 * COMMERCIAL_PAYG_ACCESS_NOTICES_ENABLED (both off by default, wording provisional). One place so the send-time check, the
 * dispatcher and the API can never disagree.
 */
final class NoticeKinds
{
    /** Whether a notice of this kind may currently be delivered or shown. */
    public static function enabled(string $kind): bool
    {
        return match (true) {
            in_array($kind, WalletNoticeDetector::KINDS, true) => WalletNoticeDetector::enabled(),
            in_array($kind, AccessNoticeDetector::KINDS, true) => AccessNoticeDetector::enabled(),
            in_array($kind, MetaAllowanceNoticeDetector::KINDS, true) => MetaAllowanceNoticeDetector::enabled(),
            in_array($kind, ConnectionNoticeDetector::KINDS, true) => ConnectionNoticeDetector::enabled(),
            in_array($kind, OnboardingNoticeDetector::KINDS, true) => OnboardingNoticeDetector::enabled(),
            default => true,
        };
    }

    /** @return list<string> the kinds whose own switch is currently off */
    public static function disabled(): array
    {
        return array_values(array_merge(
            WalletNoticeDetector::enabled() ? [] : WalletNoticeDetector::KINDS,
            AccessNoticeDetector::enabled() ? [] : AccessNoticeDetector::KINDS,
            MetaAllowanceNoticeDetector::enabled() ? [] : MetaAllowanceNoticeDetector::KINDS,
            ConnectionNoticeDetector::enabled() ? [] : ConnectionNoticeDetector::KINDS,
            OnboardingNoticeDetector::enabled() ? [] : OnboardingNoticeDetector::KINDS,
        ));
    }
}
