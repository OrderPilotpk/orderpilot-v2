<?php

namespace App\Domain\AI\Accounting;

use Carbon\Carbon;
use Carbon\CarbonInterface;

class BillingCycleResolver
{
    /** @return array{start: Carbon, end: Carbon} */
    public function current(?int $anchor, ?CarbonInterface $at = null): array
    {
        $at = ($at ? Carbon::instance($at) : Carbon::now())->startOfDay();
        $anchor = max(1, min(31, $anchor ?: 1));
        $start = $this->monthAnchor($at->year, $at->month, $anchor);
        if ($at->lt($start)) {
            $previous = $at->copy()->subMonthNoOverflow();
            $start = $this->monthAnchor($previous->year, $previous->month, $anchor);
        }

        return ['start' => $start, 'end' => $this->monthAnchor($start->copy()->addMonthNoOverflow()->year, $start->copy()->addMonthNoOverflow()->month, $anchor)];
    }

    private function monthAnchor(int $year, int $month, int $anchor): Carbon
    {
        $first = Carbon::create($year, $month, 1, 0, 0, 0, config('app.timezone'));

        return $first->addDays(min($anchor - 1, $first->daysInMonth - 1));
    }
}
