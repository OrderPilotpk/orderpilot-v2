<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialModelScope;
use App\Domain\CommercialBilling\CommercialMoney;
use App\Models\Business;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read-only: which restaurants still on weekly billing could move to the prepaid wallet today, and what blocks the others. */
final class CommercialPaygReadinessCommand extends Command
{
    protected $signature = 'commercial:payg-readiness {--business= : Only this business (UUID)} {--blocked : Only restaurants that cannot move yet}';

    protected $description = 'List weekly-billed restaurants and what is still owed or pending before each can move to prepaid billing. Changes nothing.';

    public function handle(BillingModeService $modes): int
    {
        $query = CommercialModelScope::whereLegacyWeekly(Business::query(), 'businesses.id')
            ->where(fn ($q) => $q->whereHas('commercialPricingVersions')->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('order_billing_entries')->whereColumn('order_billing_entries.business_id', 'businesses.id')));
        if ($id = $this->option('business')) {
            $query->whereKey($id);
        }

        $rows = [];
        $query->orderBy('name')->each(function (Business $business) use ($modes, &$rows): void {
            $r = $modes->readiness((string) $business->id);
            if ($this->option('blocked') && $r['eligible']) {
                return;
            }
            $b = $r['blockers'];
            $rows[] = [
                $business->id, mb_substr((string) $business->name, 0, 28), $r['eligible'] ? 'READY' : 'blocked',
                $b['open_statements'], $b['finalized_statements_with_balance'], CommercialMoney::decimal($r['outstanding_minor']),
                $b['payment_claims_awaiting_verification'], $b['fees_not_yet_on_a_statement'], CommercialMoney::decimal($r['unbilled_fee_minor']),
                $b['orders_in_progress'],
                $b['fee_records_needing_review'] + $b['completed_orders_without_a_fee_record'] + $b['adjustments_not_on_a_statement'] + $b['future_dated_pricing'],
            ];
        });

        $this->table(['business', 'name', 'move?', 'open stmts', 'unpaid stmts', 'owed PKR', 'claims waiting', 'unbilled fees', 'unbilled PKR', 'open orders', 'to review'], $rows);
        $this->info(count($rows).' weekly-billed restaurant(s) listed. Nothing was changed.');
        $this->line('Prepaid billing rollout switch: '.($modes->prepaidEnabled() ? 'ON' : 'OFF (COMMERCIAL_PREPAID_BILLING_ENABLED); no restaurant can be moved while it is off.'));

        return self::SUCCESS;
    }
}
