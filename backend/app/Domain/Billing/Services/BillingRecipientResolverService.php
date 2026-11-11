<?php

namespace App\Domain\Billing\Services;

use App\Enums\BusinessMemberRole;
use App\Models\Business;
use App\Models\BusinessMember;

final class BillingRecipientResolverService
{
    /**
     * Resolves the authoritative billing notification recipient for a business.
     * Guarantees strict tenant isolation by only evaluating the specified business.
     *
     * @return array{
     *     name: string,
     *     email: ?string,
     *     phone: ?string,
     *     recipient_type: string
     * }|null
     */
    public function resolve(string $businessId): ?array
    {
        $business = Business::withoutGlobalScopes()->find($businessId);
        if (! $business) {
            return null;
        }

        // 1. Resolve active owner user
        $ownerMember = BusinessMember::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->where('role', BusinessMemberRole::OWNER)
            ->with('user')
            ->first();

        $ownerUser = $ownerMember?->user;

        $metadata = is_array($business->metadata) ? $business->metadata : [];
        $billingMeta = is_array($metadata['billing_contact'] ?? null) ? $metadata['billing_contact'] : [];

        $customEmail = filter_var($billingMeta['email'] ?? ($metadata['contact_email'] ?? null), FILTER_VALIDATE_EMAIL) ?: null;
        $customPhone = ! empty($billingMeta['phone']) ? trim((string) $billingMeta['phone']) : null;
        $customName = ! empty($billingMeta['name']) ? trim((string) $billingMeta['name']) : null;

        $email = $customEmail ?: ($ownerUser && filter_var($ownerUser->email, FILTER_VALIDATE_EMAIL) ? $ownerUser->email : null);
        $phone = $customPhone ?: ($ownerUser?->phone ?: $business->phone);
        $name = $customName ?: ($ownerUser?->name ?: $business->name);

        if (! $email && ! $phone) {
            return null;
        }

        return [
            'name' => (string) $name,
            'email' => $email ? strtolower(trim($email)) : null,
            'phone' => $phone ? trim($phone) : null,
            'recipient_type' => $customEmail ? 'billing_contact' : 'owner',
        ];
    }
}

