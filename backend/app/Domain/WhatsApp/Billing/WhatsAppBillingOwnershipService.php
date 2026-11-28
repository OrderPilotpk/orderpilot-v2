<?php

namespace App\Domain\WhatsApp\Billing;

use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Who Meta bills for each WhatsApp BUSINESS PHONE NUMBER (contract M-3), effective-dated and append-only.
 *
 * - A number with no record is `unknown`. Unknown fails closed: its Meta cost is never counted as an OrderPilot expense and
 *   nothing is ever charged for it.
 * - `restaurant_direct`: Meta bills the restaurant (the usual case for Embedded Signup / coexistence numbers on the
 *   restaurant's own WABA). OrderPilot shows usage and estimates only.
 * - `orderpilot`: Meta/BSP bills OrderPilot, so the number's estimated Meta cost is an OrderPilot expense.
 * - Records are forward-only: an owner takes effect now or later, never retroactively, so past cost attribution is never
 *   silently re-classified. The number must belong to the restaurant's own WhatsApp connection.
 */
final class WhatsAppBillingOwnershipService
{
    /** @throws InvalidArgumentException */
    public function set(string $businessId, string $phoneNumberId, string $owner, ?CarbonInterface $effectiveFrom, string $reason, string $actorId): WhatsAppNumberBillingOwner
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_FORBIDDEN: Only a SuperAdmin can set who Meta bills.');
        }
        if (! in_array($owner, WhatsAppNumberBillingOwner::OWNERS, true)) {
            throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_INVALID: Owner must be restaurant_direct, orderpilot or unknown.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_REASON_REQUIRED: A reason of 3 to 500 characters is required.');
        }
        $now = CarbonImmutable::now()->startOfSecond();
        $from = $effectiveFrom === null ? $now : CarbonImmutable::instance($effectiveFrom)->utc()->startOfSecond();
        if ($from->lessThan($now->subMinutes(5))) {
            throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_RETROACTIVE: Ownership takes effect now or later; past usage is never re-attributed.');
        }
        $from = $from->lessThan($now) ? $now : $from;

        $ownsNumber = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $businessId)
            ->where(fn ($q) => $q->where('meta_phone_number_id', $phoneNumberId)->orWhere('phone_number_id', $phoneNumberId))->exists();
        if (! $ownsNumber) {
            throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_NUMBER_NOT_FOUND: This WhatsApp number is not connected to this restaurant.');
        }

        try {
            return DB::transaction(function () use ($businessId, $phoneNumberId, $owner, $from, $reason, $actorId, $now): WhatsAppNumberBillingOwner {
                // Serialize writers per number, including the very first record (no row exists yet to lock FOR UPDATE).
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(?)', [crc32('whatsapp_number_billing_owner:'.$phoneNumberId)]);
                }
                $latest = WhatsAppNumberBillingOwner::query()->where('phone_number_id', $phoneNumberId)->lockForUpdate()->orderByDesc('effective_from')->first();
                if ($latest && ! $from->greaterThan($latest->effective_from)) {
                    throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_NOT_LATER: A new owner must take effect after the current record.');
                }

                return WhatsAppNumberBillingOwner::query()->create([
                    'phone_number_id' => $phoneNumberId, 'business_id' => $businessId, 'owner' => $owner, 'effective_from' => $from,
                    'reason' => $reason, 'set_by_id' => $actorId, 'created_at' => $now,
                ]);
            });
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new InvalidArgumentException('WHATSAPP_BILLING_OWNER_NOT_LATER: Another owner record takes effect at that time.');
            }

            throw $exception;
        }
    }

    /** @return Collection<int, WhatsAppNumberBillingOwner> oldest first */
    public function history(string $phoneNumberId): Collection
    {
        return WhatsAppNumberBillingOwner::query()->where('phone_number_id', $phoneNumberId)->orderBy('effective_from')->get();
    }

    /**
     * A resolver over every record of these numbers (one query), for many lookups.
     *
     * @param  list<string>  $phoneNumberIds
     * @return callable(string, CarbonInterface): string
     */
    public function resolver(array $phoneNumberIds): callable
    {
        $records = WhatsAppNumberBillingOwner::query()->whereIn('phone_number_id', $phoneNumberIds ?: ['-'])->orderBy('effective_from')->get()->groupBy('phone_number_id');

        return function (string $phoneNumberId, CarbonInterface $at) use ($records): string {
            $owner = WhatsAppNumberBillingOwner::OWNER_UNKNOWN;
            foreach ($records[$phoneNumberId] ?? [] as $record) {
                if ($record->effective_from->lessThanOrEqualTo($at)) {
                    $owner = $record->owner;
                }
            }

            return $owner;
        };
    }
}
