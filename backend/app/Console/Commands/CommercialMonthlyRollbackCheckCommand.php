<?php

namespace App\Console\Commands;

use App\Models\BusinessCommercialModel;
use App\Models\RestaurantOrder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only rollback guard. Once any monthly record exists, a build that predates Phase 1 would treat those restaurants as
 * weekly-billed and could charge them, so Phase 1 is the minimum deployable release. Run this before rolling back: exit code 1 means
 * "do not deploy a build older than Phase 1". It changes nothing.
 */
class CommercialMonthlyRollbackCheckCommand extends Command
{
    protected $signature = 'commercial:monthly-rollback-check';

    protected $description = 'Read-only: report whether any monthly billing record exists, i.e. whether rolling back below the Phase 1 release is unsafe.';

    public function handle(): int
    {
        if (! Schema::hasTable('business_commercial_models')) {
            $this->info('The commercial model history table does not exist: no monthly record can exist. Rolling back is not restricted by monthly billing.');

            return self::SUCCESS;
        }

        $monthlyRows = BusinessCommercialModel::query()->where('model', BusinessCommercialModel::MODEL_MONTHLY)->count();
        $monthlyBusinesses = BusinessCommercialModel::query()->where('model', BusinessCommercialModel::MODEL_MONTHLY)->distinct()->count('business_id');
        $monthlyOrders = Schema::hasColumn('restaurant_orders', 'commercial_model')
            ? RestaurantOrder::withoutGlobalScopes()->where('commercial_model', BusinessCommercialModel::MODEL_MONTHLY)->count() : 0;

        $this->table(['Fact', 'Count'], [
            ['Monthly history rows', $monthlyRows],
            ['Restaurants that have been monthly', $monthlyBusinesses],
            ['Orders pinned monthly', $monthlyOrders],
        ]);

        if ($monthlyRows + $monthlyOrders > 0) {
            $this->error('Monthly records exist. Do NOT deploy a build older than the Phase 1 release: it does not know the monthly model.');

            return self::FAILURE;
        }
        $this->info('No monthly records exist. Rolling back is not restricted by monthly billing.');

        return self::SUCCESS;
    }
}
