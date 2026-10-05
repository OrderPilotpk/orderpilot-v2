<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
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
            if ($active) {
                if (! $this->validateCredential($active, $presentedToken, $business->id, $tableNumber)) {
                    throw new \RuntimeException('TABLE_SESSION_ACTIVE_REQUIRES_RESUME');
                }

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

    public function recoverToken(RestaurantTableSession $session): string
    {
        return Crypt::decryptString($session->encrypted_session_token);
    }
}
