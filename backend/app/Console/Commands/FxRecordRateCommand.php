<?php

namespace App\Console\Commands;

use App\Domain\AI\Financial\FxRateSnapshotResolver;
use App\Models\FxRateSnapshot;
use Carbon\Carbon;
use Illuminate\Console\Command;

class FxRecordRateCommand extends Command
{
    protected $signature = 'fx:record-rate
        {base : Base currency, for example USD}
        {quote : Quote currency, for example PKR}
        {rate : Positive decimal exchange rate}
        {--effective-from= : ISO-8601 effective start, required for historical safety}
        {--effective-until= : Optional ISO-8601 effective end}
        {--source=manual : manual, provider, admin, or bootstrap}
        {--source-reference= : Optional source reference}
        {--metadata= : Optional JSON metadata}';

    protected $description = 'Record an explicit historical FX rate snapshot';

    public function handle(FxRateSnapshotResolver $resolver): int
    {
        try {
            $base = $resolver->currency((string) $this->argument('base'));
            $quote = $resolver->currency((string) $this->argument('quote'));
            if ($base === $quote) {
                throw new \InvalidArgumentException('Base and quote currencies must differ.');
            }
            $rate = (string) $this->argument('rate');
            if (! preg_match('/^(?:\d+)(?:\.\d{1,12})?$/', trim($rate)) || bccomp($rate, '0', 12) <= 0) {
                throw new \InvalidArgumentException('Rate must be a positive decimal string.');
            }
            $effectiveFrom = $this->option('effective-from');
            if (! is_string($effectiveFrom) || trim($effectiveFrom) === '') {
                throw new \InvalidArgumentException('--effective-from is required.');
            }
            $from = Carbon::parse($effectiveFrom);
            $until = $this->option('effective-until') ? Carbon::parse((string) $this->option('effective-until')) : null;
            if ($until && $until->lessThanOrEqualTo($from)) {
                throw new \InvalidArgumentException('effective-until must be after effective-from.');
            }
            $source = (string) $this->option('source');
            if (! in_array($source, [FxRateSnapshot::SOURCE_MANUAL, FxRateSnapshot::SOURCE_PROVIDER, FxRateSnapshot::SOURCE_ADMIN, FxRateSnapshot::SOURCE_BOOTSTRAP], true)) {
                throw new \InvalidArgumentException('Unsupported FX source.');
            }
            $metadata = null;
            if ($this->option('metadata')) {
                $metadata = json_decode((string) $this->option('metadata'), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($metadata)) {
                    throw new \InvalidArgumentException('metadata must be a JSON object.');
                }
            }

            $snapshot = FxRateSnapshot::query()->create([
                'base_currency' => $base,
                'quote_currency' => $quote,
                'rate' => bcadd($rate, '0', 12),
                'effective_from' => $from,
                'effective_until' => $until,
                'source' => $source,
                'source_reference' => $this->option('source-reference'),
                'captured_at' => now(),
                'metadata' => $metadata,
            ]);
            $this->line("Recorded FX snapshot {$snapshot->id}: 1 {$base} = {$snapshot->rate} {$quote}");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
