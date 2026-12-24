<?php

namespace App\Domain\CommercialBilling;

use App\Models\BusinessBillingMode;
use App\Models\BusinessCommercialModel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * The SQL twin of BillingModeService::modelFor(): constrains any query to the restaurants that are on a given commercial model
 * RIGHT NOW. Every list, job and report that used to read business_billing_modes directly uses this instead, so a query can
 * never disagree with the single-restaurant answer (a parity test compares the two for every history shape).
 *
 * Rule (identical to modelFor with no date):
 *   1. The latest history row (highest sequence) whose effective_from is not in the future decides.
 *   2. With no such row, a business_billing_modes prepaid row means payg (its effective_from is ignored, exactly as before).
 *   3. With neither, the restaurant is legacy weekly.
 * A history row with an unknown model value matches no model: such a restaurant is simply selected by no scope (fail closed).
 */
final class CommercialModelScope
{
    /**
     * @param  Builder|EloquentBuilder  $query
     * @param  string  $businessColumn  The qualified column holding the business id (for example `businesses.id`).
     */
    public static function whereModel($query, string $businessColumn, string $model, ?CarbonInterface $now = null)
    {
        $now ??= now();

        return $query->where(function ($where) use ($businessColumn, $model, $now) {
            $where->whereExists(self::latestHistoryIs($businessColumn, $model, $now));

            if ($model === BusinessCommercialModel::MODEL_PAYG) {
                $where->orWhere(function ($fallback) use ($businessColumn, $now) {
                    $fallback->whereNotExists(self::anyEligibleHistory($businessColumn, $now))->whereExists(self::prepaidRow($businessColumn));
                });
            } elseif ($model === BusinessCommercialModel::MODEL_LEGACY_WEEKLY) {
                $where->orWhere(function ($fallback) use ($businessColumn, $now) {
                    $fallback->whereNotExists(self::anyEligibleHistory($businessColumn, $now))->whereNotExists(self::prepaidRow($businessColumn));
                });
            }
        });
    }

    public static function wherePayg($query, string $businessColumn, ?CarbonInterface $now = null)
    {
        return self::whereModel($query, $businessColumn, BusinessCommercialModel::MODEL_PAYG, $now);
    }

    public static function whereMonthly($query, string $businessColumn, ?CarbonInterface $now = null)
    {
        return self::whereModel($query, $businessColumn, BusinessCommercialModel::MODEL_MONTHLY, $now);
    }

    public static function whereLegacyWeekly($query, string $businessColumn, ?CarbonInterface $now = null)
    {
        return self::whereModel($query, $businessColumn, BusinessCommercialModel::MODEL_LEGACY_WEEKLY, $now);
    }

    private static function latestHistoryIs(string $businessColumn, string $model, CarbonInterface $now): \Closure
    {
        return function ($sub) use ($businessColumn, $model, $now) {
            $sub->selectRaw('1')->from('business_commercial_models as h')
                ->whereColumn('h.business_id', $businessColumn)
                ->where('h.model', $model)
                ->where('h.effective_from', '<=', $now)
                ->whereRaw('h.sequence = (select max(h2.sequence) from business_commercial_models as h2 where h2.business_id = h.business_id and h2.effective_from <= ?)', [$now]);
        };
    }

    private static function anyEligibleHistory(string $businessColumn, CarbonInterface $now): \Closure
    {
        return function ($sub) use ($businessColumn, $now) {
            $sub->selectRaw('1')->from('business_commercial_models as h')
                ->whereColumn('h.business_id', $businessColumn)
                ->where('h.effective_from', '<=', $now);
        };
    }

    private static function prepaidRow(string $businessColumn): \Closure
    {
        return function ($sub) use ($businessColumn) {
            $sub->selectRaw('1')->from('business_billing_modes as m')
                ->whereColumn('m.business_id', $businessColumn)
                ->where('m.mode', BusinessBillingMode::MODE_PREPAID);
        };
    }
}
