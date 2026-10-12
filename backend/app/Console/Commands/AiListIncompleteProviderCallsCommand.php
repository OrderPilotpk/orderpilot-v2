<?php

namespace App\Console\Commands;

use App\Models\AiProviderCall;
use Illuminate\Console\Command;

class AiListIncompleteProviderCallsCommand extends Command
{
    protected $signature = 'ai:list-incomplete-provider-calls {--limit=100}';

    protected $description = 'List prepared or incomplete AI provider attempts requiring reconciliation';

    public function handle(): int
    {
        $calls = AiProviderCall::query()
            ->whereIn('metering_state', [AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE])
            ->orderBy('started_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'business_id', 'provider', 'provider_mode', 'requested_model', 'spend_reservation_id', 'metering_state', 'failure_stage', 'started_at']);

        $this->table(['Attempt ID', 'Business', 'Provider', 'Mode', 'Requested model', 'Reservation', 'State', 'Failure stage', 'Started'], $calls->map(fn (AiProviderCall $call) => [
            $call->id, $call->business_id, $call->provider, $call->provider_mode, $call->requested_model,
            $call->spend_reservation_id, $call->metering_state, $call->failure_stage, $call->started_at?->toIso8601String(),
        ])->all());

        return self::SUCCESS;
    }
}
