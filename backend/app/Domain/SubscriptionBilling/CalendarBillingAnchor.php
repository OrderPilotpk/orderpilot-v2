<?php

namespace App\Domain\SubscriptionBilling;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use InvalidArgumentException;

/** Calendar-month boundaries in the business timezone, persisted as UTC instants. */
final class CalendarBillingAnchor
{
    public function nextBoundary(CarbonInterface $after, int $anchorDay, string $timezone, bool $preserveTime = true): CarbonImmutable
    {
        if ($anchorDay < 1 || $anchorDay > 31) {
            throw new InvalidArgumentException('SUBSCRIPTION_ANCHOR_DAY_INVALID: Anchor day must be between 1 and 31.');
        }
        $zone = new DateTimeZone($timezone);
        $local = CarbonImmutable::instance($after)->setTimezone($zone);
        $hour = $preserveTime ? $local->hour : 0;
        $minute = $preserveTime ? $local->minute : 0;
        $second = $preserveTime ? $local->second : 0;

        $candidate = $this->anchoredDate($local->year, $local->month, $anchorDay, $zone, $hour, $minute, $second);
        if ($candidate->lessThanOrEqualTo($local)) {
            $month = $local->startOfMonth()->addMonth();
            $candidate = $this->anchoredDate($month->year, $month->month, $anchorDay, $zone, $hour, $minute, $second);
        }
        return $candidate->utc();
    }

    public function anchoredDate(int $year, int $month, int $anchorDay, DateTimeZone|string $timezone, int $hour = 0, int $minute = 0, int $second = 0): CarbonImmutable
    {
        $first = CarbonImmutable::create($year, $month, 1, $hour, $minute, $second, $timezone);
        $targetDay = min($anchorDay, $first->endOfMonth()->day);
        return $first->setDay($targetDay);
    }

    public function previousBoundary(CarbonInterface $boundary, int $anchorDay, string $timezone, bool $preserveTime = true): CarbonImmutable
    {
        $zone = new DateTimeZone($timezone);
        $local = CarbonImmutable::instance($boundary)->setTimezone($zone);
        $previousMonth = $local->startOfMonth()->subMonth();
        $hour = $preserveTime ? $local->hour : 0;
        $minute = $preserveTime ? $local->minute : 0;
        $second = $preserveTime ? $local->second : 0;

        return $this->anchoredDate($previousMonth->year, $previousMonth->month, $anchorDay, $zone, $hour, $minute, $second)->utc();
    }
}
