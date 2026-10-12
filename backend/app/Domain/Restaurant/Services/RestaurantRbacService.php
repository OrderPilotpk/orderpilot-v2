<?php

namespace App\Domain\Restaurant\Services;

use App\Enums\BusinessMemberRole;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;

class RestaurantRbacService
{
    /**
     * Sensitive workspace fields that only an Owner (or SuperAdmin) is allowed to modify.
     */
    public const OWNER_ONLY_WORKSPACE_FIELDS = [
        'name',
        'currency',
        'timezone',
        'payment_methods',
        'payment_settings',
        'ai_active',
    ];

    /**
     * Permissions mapped to allowed roles.
     */
    public const PERMISSION_ROLE_MAP = [
        // Workspace & Identity
        'workspace.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'workspace.update.operational' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'workspace.update.sensitive' => [BusinessMemberRole::OWNER->value],
        'workspace.logo.upload' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'subscription.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],

        // WhatsApp Gateway Management
        'whatsapp.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'whatsapp.mutate' => [BusinessMemberRole::OWNER->value],

        // Conversations / Inbox
        'conversations.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'conversations.reply' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'conversations.takeover' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],

        // Orders & Fulfillment
        'orders.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.create' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.update_status' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.confirm' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.unconfirm' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'orders.start_preparing' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.mark_ready' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.complete' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.cancel_unpaid' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.cancel_paid' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'orders.settle_cash' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'orders.verify_payment' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'orders.reject_payment' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'orders.view_receipt' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
        'kitchen.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'kitchen.handoff' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],

        // Customers
        'customers.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'customers.manage' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],

        // Catalog & Menu
        'catalog.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'catalog.mutate' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],

        // Knowledge Base
        'knowledge.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'knowledge.mutate' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],

        // Table Ordering Settings
        'table_ordering.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value, BusinessMemberRole::OPERATOR->value],
        'table_ordering.mutate' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],

        // Analytics
        'analytics.view' => [BusinessMemberRole::OWNER->value, BusinessMemberRole::MANAGER->value],
    ];

    /**
     * Validate whether the user's role can update the given workspace fields.
     * Returns null if allowed, or an error message if disallowed.
     *
     * @param  array<string>  $attemptedFields
     */
    public static function validateWorkspaceUpdateFields(string $role, array $attemptedFields): ?string
    {
        if (in_array($role, [
            BusinessMemberRole::OWNER->value,
            BusinessMemberRole::PLATFORM_ADMIN->value,
            BusinessMemberRole::PLATFORM_SUPER_ADMIN->value,
        ], true)) {
            return null;
        }

        $disallowed = array_intersect($attemptedFields, self::OWNER_ONLY_WORKSPACE_FIELDS);
        if (! empty($disallowed)) {
            return 'Only business owners can modify '.implode(', ', $disallowed).'.';
        }

        return null;
    }

    /**
     * Check if a member role satisfies a given permission.
     */
    public static function roleCan(string $role, string $permission): bool
    {
        if (in_array($role, [
            BusinessMemberRole::OWNER->value,
            BusinessMemberRole::PLATFORM_ADMIN->value,
            BusinessMemberRole::PLATFORM_SUPER_ADMIN->value,
        ], true)) {
            return true;
        }

        $allowed = self::PERMISSION_ROLE_MAP[$permission] ?? [];

        return in_array($role, $allowed, true);
    }

    /**
     * Check if a user has permission within a specific business.
     */
    public static function can(User $user, Business $business, string $permission): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $member = BusinessMember::where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if (! $member) {
            return false;
        }

        $role = $member->role instanceof BusinessMemberRole ? $member->role->value : (string) $member->role;

        return self::roleCan($role, $permission);
    }
}
