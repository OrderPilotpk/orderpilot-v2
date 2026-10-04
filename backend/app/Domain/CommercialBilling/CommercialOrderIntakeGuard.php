<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\CommercialBillingAccountControl;

final class CommercialOrderIntakeGuard
{
    /**
     * Managed billable channel set.
     */
    public const MANAGED_BILLABLE_SOURCES = [
        CommercialSourceNormalizer::WHATSAPP_AI,
        CommercialSourceNormalizer::TABLE_QR,
        CommercialSourceNormalizer::WEB,
    ];

    /**
     * Determine if a channel is an OrderPilot-managed billable channel subject to restriction.
     */
    public function isManagedBillableSource(string $source): bool
    {
        $normalized = $this->normalizeChannel($source);

        return in_array($normalized, self::MANAGED_BILLABLE_SOURCES, true);
    }

    /**
     * Normalize channel to canonical commercial channel.
     */
    public function normalizeChannel(string $source): string
    {
        $source = strtolower(trim($source));

        return match ($source) {
            CommercialSourceNormalizer::WHATSAPP_AI => CommercialSourceNormalizer::WHATSAPP_AI,
            'qr_menu', CommercialSourceNormalizer::TABLE_QR => CommercialSourceNormalizer::TABLE_QR,
            CommercialSourceNormalizer::WEB, 'storefront', 'online' => CommercialSourceNormalizer::WEB,
            'manual', 'dashboard', 'pos', CommercialSourceNormalizer::MANUAL => CommercialSourceNormalizer::MANUAL,
            CommercialSourceNormalizer::ADMIN => CommercialSourceNormalizer::ADMIN,
            default => CommercialSourceNormalizer::UNSUPPORTED,
        };
    }

    /**
     * Check if business is currently restricted.
     */
    public function isRestricted(Business|string $business): bool
    {
        $businessId = $business instanceof Business ? $business->id : $business;

        $control = CommercialBillingAccountControl::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->first();

        return (bool) ($control?->is_restricted ?? false);
    }

    /**
     * Check whether intake of a new order is allowed for the given source.
     */
    public function allowsIntake(Business|string $business, string $source): bool
    {
        if (! $this->isManagedBillableSource($source)) {
            return true;
        }

        return ! $this->isRestricted($business);
    }

    /**
     * Assert that intake of a new order is allowed.
     *
     * MUST be called under an active Business row lock, AFTER idempotency checks.
     *
     * @throws CommercialOrderRestrictedException
     */
    public function assertIntakeAllowed(Business|string $business, string $source): void
    {
        if (! $this->allowsIntake($business, $source)) {
            throw new CommercialOrderRestrictedException(
                'ORDERING_TEMPORARILY_UNAVAILABLE: '.CommercialOrderRestrictedException::SAFE_MESSAGE
            );
        }
    }
}
