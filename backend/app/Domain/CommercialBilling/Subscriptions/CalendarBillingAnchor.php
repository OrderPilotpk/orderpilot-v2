<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Calendar-month arithmetic on the stored billing anchor (spec §8.3). Every boundary is recomputed from (anchor day, anchor local time,
 * pinned timezone) and the start's local year-month, never by adding a month to the previous boundary: a 31st clips to the month length
 * and returns (Jan 31 -> Feb 28 -> Mar 31), and a wall-clock time that a DST change skipped is shifted for that one boundary only.
 */
final class CalendarBillingAnchor
{
    /** The stored anchor of an instant: its local day of month and its local wall-clock time. @return array{day: int, time: string} */
    public static function anchorOf(CarbonInterface $instant, string $timezone): array
    {
        $local = CarbonImmutable::instance($instant)->setTimezone($timezone);

        return ['day' => (int) $local->format('j'), 'time' => $local->format('H:i:s')];
    }

    /** The boundary `$months` calendar months after the local month of `$start`, strictly after `$start`. */
    public static function boundaryAfter(CarbonInterface $start, int $anchorDay, string $anchorTime, string $timezone, int $months = 1): CarbonImmutable
    {
        $local = CarbonImmutable::instance($start)->setTimezone($timezone);
        $first = $local->startOfMonth();
        for ($extra = 0; $extra < 3; $extra++) {
            $month = $first->addMonthsNoOverflow($months + $extra);
            $day = min(max(1, $anchorDay), $month->daysInMonth);
            [$h, $i, $s] = array_map('intval', explode(':', $anchorTime) + [0, 0, 0]);
            $boundary = CarbonImmutable::create((int) $month->format('Y'), (int) $month->format('n'), $day, $h, $i, $s, $timezone)->utc();
            if ($boundary->greaterThan($start)) {
                return $boundary;
            }
        }

        return CarbonImmutable::instance($start)->addMonthNoOverflow()->utc();   // unreachable for a valid anchor; never loops or returns a past end
    }
}
