<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Models\Business;
use App\Models\BusinessSubscription;
use Illuminate\Support\Facades\DB;

/**
 * Takes the subscription part of the lock chain in the documented order (spec §17): business row -> subscription row. Must run inside a
 * transaction. The reference advisory lock sits between the two in the payment paths; those callers take it themselves before calling in
 * (a lock already held by the same transaction is simply re-entered). lockForUpdate is a no-op on SQLite; PostgreSQL concurrency tests
 * prove the serialisation.
 */
final class SubscriptionLocks
{
    /** @return array{0: Business, 1: BusinessSubscription} */
    public static function lock(string $subscriptionId): array
    {
        $businessId = BusinessSubscription::query()->whereKey($subscriptionId)->value('business_id');
        if ($businessId === null) {
            throw new SubscriptionException('SUBSCRIPTION_NOT_FOUND', 'The subscription does not exist.', 404);
        }
        /** @var Business $business */
        $business = Business::withoutGlobalScopes()->whereKey($businessId)->lockForUpdate()->firstOrFail();
        /** @var BusinessSubscription $subscription */
        $subscription = BusinessSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->firstOrFail();

        return [$business, $subscription];
    }

    /** Locks the business row only (creation: there is no subscription row yet). */
    public static function lockBusiness(string $businessId): Business
    {
        return Business::withoutGlobalScopes()->whereKey($businessId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Optimistic write on top of the row lock: the update only applies while lock_version is still the value that was read, and bumps it.
     * Two writers that somehow bypass the row lock can therefore never both succeed.
     *
     * @param array<string, mixed> $attributes
     */
    public static function mutate(BusinessSubscription $subscription, array $attributes): BusinessSubscription
    {
        $version = (int) $subscription->lock_version;
        $affected = DB::table('business_subscriptions')->where('id', $subscription->id)->where('lock_version', $version)
            ->update($attributes + ['lock_version' => $version + 1, 'updated_at' => now()]);
        if ($affected !== 1) {
            throw new SubscriptionException('SUBSCRIPTION_VERSION_CONFLICT', 'The subscription changed while this action was running. Reload and try again.', 409);
        }

        return $subscription->fresh();
    }

    public static function assertVersion(BusinessSubscription $subscription, ?int $expected): void
    {
        if ($expected !== null && (int) $subscription->lock_version !== $expected) {
            throw new SubscriptionException('SUBSCRIPTION_VERSION_CONFLICT', 'The subscription changed since it was read. Reload and try again.', 409);
        }
    }
}
