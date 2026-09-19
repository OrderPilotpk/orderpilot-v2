<?php

namespace App\Domain\Restaurant\Services;

use App\Enums\BusinessMemberRole;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;

class OrderAuthorizationContext
{
    public function __construct(
        public readonly ?string $actorId,
        public readonly ?string $actorEmail,
        public readonly ?string $actorRole,
        public readonly bool $canOverrideOperatingHours,
        public readonly bool $canApplyManualDiscount,
        public readonly bool $isAi = false
    ) {}

    /**
     * Build trusted context for an authenticated user within a business.
     */
    public static function forUser(?User $user, Business $business): self
    {
        if (!$user) {
            return new self(
                actorId: null,
                actorEmail: null,
                actorRole: null,
                canOverrideOperatingHours: false,
                canApplyManualDiscount: false,
                isAi: false
            );
        }

        $member = BusinessMember::where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if (!$member) {
            return new self(
                actorId: (string) $user->id,
                actorEmail: $user->email ?? $user->name ?? (string) $user->id,
                actorRole: null,
                canOverrideOperatingHours: false,
                canApplyManualDiscount: false,
                isAi: false
            );
        }

        $role = $member->role instanceof BusinessMemberRole ? $member->role->value : (string) $member->role;

        $operatorPermissions = $business->metadata['operator_permissions'] ?? [];
        $operatorCanOverrideHours = !empty($operatorPermissions['override_operating_hours']);
        $operatorCanDiscount = !empty($operatorPermissions['apply_manual_discount']);

        $canOverrideHours = match ($role) {
            BusinessMemberRole::OWNER->value,
            BusinessMemberRole::PLATFORM_ADMIN->value,
            BusinessMemberRole::PLATFORM_SUPER_ADMIN->value,
            BusinessMemberRole::MANAGER->value => true,
            BusinessMemberRole::OPERATOR->value => $operatorCanOverrideHours,
            default => false,
        };

        $canDiscount = match ($role) {
            BusinessMemberRole::OWNER->value,
            BusinessMemberRole::PLATFORM_ADMIN->value,
            BusinessMemberRole::PLATFORM_SUPER_ADMIN->value,
            BusinessMemberRole::MANAGER->value => true,
            BusinessMemberRole::OPERATOR->value => $operatorCanDiscount,
            default => false,
        };

        return new self(
            actorId: (string) $user->id,
            actorEmail: $user->email ?? $user->name ?? (string) $user->id,
            actorRole: $role,
            canOverrideOperatingHours: $canOverrideHours,
            canApplyManualDiscount: $canDiscount,
            isAi: false
        );
    }

    /**
     * AI tools context - strictly forbidden from manual overrides or discounts.
     */
    public static function forAi(): self
    {
        return new self(
            actorId: 'ai_tool',
            actorEmail: 'ai@system.orderpilot',
            actorRole: 'ai',
            canOverrideOperatingHours: false,
            canApplyManualDiscount: false,
            isAi: true
        );
    }

    /**
     * Default unprivileged context when no server authorization context is provided.
     */
    public static function unauthorized(): self
    {
        return new self(
            actorId: null,
            actorEmail: null,
            actorRole: 'unauthorized',
            canOverrideOperatingHours: false,
            canApplyManualDiscount: false,
            isAi: false
        );
    }
}
