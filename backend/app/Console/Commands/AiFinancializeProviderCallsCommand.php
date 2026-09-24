<?php

namespace App\Console\Commands;

use App\Domain\AI\Accounting\AiSpendReservationSettlementService;
use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Models\AiProviderCall;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AiFinancializeProviderCallsCommand extends Command
{
    protected $signature = 'ai:financialize-provider-calls
        {--business= : Restrict to a business UUID}
        {--from= : Restrict by created_at ISO date}
        {--to= : Restrict by created_at ISO date}
        {--limit= : Maximum calls to process}';

    protected $description = 'Financialize eligible USD-priced provider calls using historical FX and fee snapshots';

    public function handle(AiProviderCallFinancializer $financializer, AiSpendReservationSettlementService $settlements): int
    {
        $query = AiProviderCall::query()
            ->where('cost_status', 'calculated')
            ->whereIn('financial_status', ['pending', 'unresolved_fx', 'unresolved_fee']);
        if ($this->option('business')) {
            $query->where('business_id', (string) $this->option('business'));
        }
        if ($this->option('from')) {
            $query->where('created_at', '>=', Carbon::parse((string) $this->option('from')));
        }
        if ($this->option('to')) {
            $query->where('created_at', '<=', Carbon::parse((string) $this->option('to')));
        }
        if ($this->option('limit')) {
            $query->limit(max(0, (int) $this->option('limit')));
        }

        $counts = [];
        foreach ($query->orderBy('created_at')->get() as $call) {
            $result = $financializer->financialize($call);
            $settlements->settleForProviderCall($call->refresh());
            $counts[$result->financial_status] = ($counts[$result->financial_status] ?? 0) + 1;
        }

        $this->line('Processed '.array_sum($counts).' provider calls.');
        foreach ($counts as $status => $count) {
            $this->line("{$status}: {$count}");
        }

        return self::SUCCESS;
    }
}
