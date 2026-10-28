<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Shared per-business row barrier for PPO event and statement writers. */
final class CommercialFinancialBarrier
{
    public function assertReadCommitted(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $row = $connection->selectOne('SHOW transaction_isolation');
        if (($row->transaction_isolation ?? null) !== 'read committed') {
            throw new LogicException('PPO_FINANCIAL_BARRIER_ISOLATION_UNSUPPORTED: Cutoff reconciliation and statement finalization require PostgreSQL READ COMMITTED isolation.');
        }
    }

    public function lockBusiness(string $businessId): Business
    {
        return Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
    }
}
