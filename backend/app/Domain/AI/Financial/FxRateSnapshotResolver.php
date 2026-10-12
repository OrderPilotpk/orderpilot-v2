<?php

namespace App\Domain\AI\Financial;

use App\Models\FxRateSnapshot;
use Carbon\CarbonInterface;

class FxRateSnapshotResolver
{
    public function resolve(string $baseCurrency, string $quoteCurrency, CarbonInterface $at): FxRateSnapshot
    {
        $baseCurrency = $this->currency($baseCurrency);
        $quoteCurrency = $this->currency($quoteCurrency);
        $matches = FxRateSnapshot::query()
            ->where('base_currency', $baseCurrency)
            ->where('quote_currency', $quoteCurrency)
            ->where('effective_from', '<=', $at)
            ->where(function ($query) use ($at) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $at);
            })
            ->get();

        if ($matches->count() !== 1) {
            throw new FxRateResolutionException($matches->isEmpty()
                ? 'No historical FX snapshot covers the provider call timestamp.'
                : 'Multiple historical FX snapshots overlap the provider call timestamp.');
        }

        return $matches->first();
    }

    public function currency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new FxRateResolutionException('Currency must be a three-letter ISO code.');
        }

        return $currency;
    }
}
