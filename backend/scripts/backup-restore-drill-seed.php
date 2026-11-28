<?php

/**
 * Seeds a small, realistic dataset for scripts/backup-restore-drill.sh. Run ONLY through the drill (php artisan tinker --execute),
 * which has already proved the connection is the throw-away container. Refuses to run anywhere else.
 *
 * Three restaurants, each with an owner / manager / operator, menu, customers, conversations and messages, orders with items, a
 * billing entry, statements, a verified and a pending wallet top-up, and real wallet ledger movement (credit, hold, settled
 * debit, released hold, refund reversal), so that the restore is checked against money, not just rows.
 */

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\WalletTransaction;

if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test'
    || ! in_array(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost'], true) || ! getenv('DISPOSABLE_PG_TOKEN')) {
    fwrite(STDERR, "Refusing to seed: this is not the disposable drill database.\n");
    exit(3);
}

$seeder = new class
{
    use \Tests\Support\SeedsTenantAuditData;

    /** @return array<string, mixed> */
    public function tenant(string $marker): array
    {
        return $this->makeTenant($marker);
    }
};

$wallet = app(WalletService::class);
$admin = \App\Models\User::query()->where('is_superadmin', true)->first();

foreach (['DRILLA', 'DRILLB', 'DRILLC'] as $marker) {
    $tenant = $seeder->tenant($marker);
    $id = (string) $tenant['business']->id;

    // Ledger movement beyond the first credit: one settled order commission, one released hold, one open hold, one refund of the commission.
    $wallet->reserve($id, 7_500, 'restaurant_order', "{$marker}-o1", "{$marker}-hold-1");
    $wallet->settle($id, 'restaurant_order', "{$marker}-o1", 7_500, "{$marker}-settle-1");
    $wallet->reserve($id, 3_000, 'restaurant_order', "{$marker}-o2", "{$marker}-hold-2");
    $wallet->release($id, 'restaurant_order', "{$marker}-o2", "{$marker}-release-2");
    $wallet->reserve($id, 4_500, 'restaurant_order', "{$marker}-o3", "{$marker}-hold-3"); // stays open
    $wallet->reserve($id, 1_500, 'restaurant_order', "{$marker}-o4", "{$marker}-hold-4");
    $wallet->settle($id, 'restaurant_order', "{$marker}-o4", 1_500, "{$marker}-settle-4");
    $debit = WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->where('source_id', "{$marker}-o4")->where('type', 'debit')->firstOrFail();
    $wallet->reverse($id, (string) $debit->id, 'Drill refund', "{$marker}-reverse-4", 'user', $admin ? (string) $admin->id : null);
}

$businesses = Business::withoutGlobalScopes()->count();
$ledger = WalletTransaction::withoutGlobalScopes()->count();
echo "seeded {$businesses} businesses, {$ledger} wallet ledger rows\n";
