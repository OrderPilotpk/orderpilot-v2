<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderChangeRequest;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class RestaurantTableSessionService
{
    public function findActive(string $businessId, string $tableNumber): ?RestaurantTableSession
    {
        return RestaurantTableSession::where('business_id', $businessId)
            ->where('table_number', $tableNumber)
            ->where('status', 'active')
            ->where('active_slot', 1)
            ->first();
    }

    public function validateCredential(?RestaurantTableSession $session, ?string $token, string $businessId, string $tableNumber): bool
    {
        return $session !== null
            && $session->status === 'active'
            && $session->active_slot === 1
            && $session->business_id === $businessId
            && $session->table_number === $tableNumber
            && is_string($token)
            && $token !== ''
            && hash_equals($session->session_token_hash, hash('sha256', $token));
    }

    /** @return array{session: RestaurantTableSession, token: string, created: bool} */
    public function acquireForOrder(Business $business, string $tableNumber, ?string $customerId, ?string $presentedToken): array
    {
        return DB::transaction(function () use ($business, $tableNumber, $customerId, $presentedToken) {
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $active = $this->findActive($business->id, $tableNumber);
            if ($active && ! $this->validateCredential($active, $presentedToken, $business->id, $tableNumber)) {
                // A visit whose orders were all rejected or cancelled no longer holds the table: it is closed and the next party
                // starts a new visit. A visit with any live order still blocks (the guest must resume it with its token).
                if ($this->holdsTable($active)) {
                    throw new \RuntimeException('TABLE_SESSION_ACTIVE_REQUIRES_RESUME');
                }
                $this->releaseWithoutLiveOrders($active);
                $active = null;
            }
            if ($active) {

                $updates = ['last_activity_at' => now()];
                if (! $active->primary_customer_id && $customerId) {
                    $updates['primary_customer_id'] = $customerId;
                }
                $active->update($updates);

                return ['session' => $active->fresh(), 'token' => $this->recoverToken($active), 'created' => false];
            }

            if (is_string($presentedToken) && $presentedToken !== '') {
                throw new \RuntimeException('TABLE_SESSION_INVALID');
            }

            $token = bin2hex(random_bytes(32));
            $session = RestaurantTableSession::create([
                'business_id' => $business->id,
                'table_number' => $tableNumber,
                'primary_customer_id' => $customerId,
                'status' => 'active',
                'active_slot' => 1,
                'session_token_hash' => hash('sha256', $token),
                'encrypted_session_token' => Crypt::encryptString($token),
                'opened_at' => now(),
                'last_activity_at' => now(),
            ]);

            return ['session' => $session, 'token' => $token, 'created' => true];
        });
    }

    /** Whether the visit still holds its table: it has at least one order that is not cancelled (rejected orders are cancelled). */
    public function holdsTable(RestaurantTableSession $session): bool
    {
        return RestaurantOrder::withoutGlobalScopes()
            ->where('business_id', $session->business_id)
            ->where('table_session_id', $session->id)
            ->where('status', '!=', 'cancelled')
            ->exists();
    }

    /** Closes a visit that has no live order (called under the business row lock) and resolves its open requests. */
    private function releaseWithoutLiveOrders(RestaurantTableSession $session): void
    {
        $now = now();
        RestaurantOrderChangeRequest::withoutGlobalScopes()
            ->where('business_id', $session->business_id)
            ->where('table_session_id', $session->id)
            ->whereIn('status', ['requested', 'acknowledged'])
            ->update(['status' => 'resolved', 'active_slot' => null, 'resolved_at' => $now, 'resolution_note' => 'The table visit ended with no live orders.']);
        RestaurantTableServiceRequest::withoutGlobalScopes()
            ->where('business_id', $session->business_id)
            ->where('table_session_id', $session->id)
            ->whereIn('status', ['requested', 'acknowledged'])
            ->update(['status' => 'resolved', 'active_slot' => null, 'resolved_at' => $now]);
        $session->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => $now, 'last_activity_at' => $now]);
    }

    public function recoverToken(RestaurantTableSession $session): string
    {
        return Crypt::decryptString($session->encrypted_session_token);
    }
}
