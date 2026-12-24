<?php

namespace Tests\Feature\MonthlyPhase3\Lifecycle;

use App\Domain\CommercialBilling\Subscriptions\CalendarBillingAnchor;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Calendar-month arithmetic from the stored anchor (spec §8.3): no drift, clipping, leap years and DST zones. */
class CalendarArithmeticTest extends TestCase
{
    private function next(string $startUtc, int $day, string $time, string $tz, int $months = 1): string
    {
        return CalendarBillingAnchor::boundaryAfter(CarbonImmutable::parse($startUtc, 'UTC'), $day, $time, $tz, $months)->setTimezone($tz)->format('Y-m-d H:i:s');
    }

    /** Walks `$count` successive boundaries the way early renewals do (each period starts where the last ended). @return list<string> local times */
    private function walk(string $startLocal, string $tz, int $count): array
    {
        $start = CarbonImmutable::parse($startLocal, $tz)->utc();
        $anchor = CalendarBillingAnchor::anchorOf($start, $tz);
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $start = CalendarBillingAnchor::boundaryAfter($start, $anchor['day'], $anchor['time'], $tz);
            $out[] = $start->setTimezone($tz)->format('Y-m-d H:i:s');
        }

        return $out;
    }

    public function test_the_31st_clips_and_never_drifts(): void
    {
        $this->assertSame(['2026-02-28 10:15:00', '2026-03-31 10:15:00', '2026-04-30 10:15:00', '2026-05-31 10:15:00', '2026-06-30 10:15:00'], $this->walk('2026-01-31 10:15:00', 'UTC', 5));
    }

    public function test_the_30th_and_29th_clip_in_february(): void
    {
        $this->assertSame(['2026-02-28 00:00:00', '2026-03-30 00:00:00'], $this->walk('2026-01-30 00:00:00', 'UTC', 2));
        $this->assertSame(['2026-02-28 00:00:00', '2026-03-29 00:00:00'], $this->walk('2026-01-29 00:00:00', 'UTC', 2));
    }

    public function test_leap_years_use_the_29th_of_february_and_return_to_the_31st(): void
    {
        $this->assertSame(['2028-02-29 08:00:00', '2028-03-31 08:00:00'], $this->walk('2028-01-31 08:00:00', 'UTC', 2));
        $this->assertSame(['2028-02-29 08:00:00', '2028-03-29 08:00:00'], $this->walk('2028-01-29 08:00:00', 'UTC', 2));
        $this->assertSame('2028-02-29 00:00:00', $this->next('2028-01-30 00:00:00', 30, '00:00:00', 'UTC'));
    }

    public function test_year_end_rolls_into_the_next_year(): void
    {
        $this->assertSame(['2027-01-15 09:00:00', '2027-02-15 09:00:00'], $this->walk('2026-12-15 09:00:00', 'UTC', 2));
    }

    public function test_a_twelve_month_walk_returns_to_the_anchor_day(): void
    {
        $walk = $this->walk('2026-01-31 00:00:00', 'UTC', 13);
        $this->assertSame('2027-01-31 00:00:00', $walk[11]);
        $this->assertSame('2027-02-28 00:00:00', $walk[12]);
    }

    public function test_multiple_months_are_recomputed_from_the_anchor_not_chained(): void
    {
        $this->assertSame('2026-03-31 00:00:00', $this->next('2026-01-31 00:00:00', 31, '00:00:00', 'UTC', 2));
        $this->assertSame('2026-04-30 00:00:00', $this->next('2026-01-31 00:00:00', 31, '00:00:00', 'UTC', 3));
    }

    public function test_the_business_timezone_decides_the_calendar_day_not_utc(): void
    {
        // 2026-01-31 20:00 UTC is already 2026-02-01 01:00 in Karachi (UTC+5): the local anchor day is the 1st.
        $start = CarbonImmutable::parse('2026-01-31 20:00:00', 'UTC');
        $anchor = CalendarBillingAnchor::anchorOf($start, 'Asia/Karachi');
        $this->assertSame(['day' => 1, 'time' => '01:00:00'], $anchor);
        $this->assertSame('2026-03-01 01:00:00', $this->next('2026-01-31 20:00:00', $anchor['day'], $anchor['time'], 'Asia/Karachi'));
    }

    public function test_dst_spring_forward_keeps_the_local_time_and_does_not_drift_afterwards(): void
    {
        // New York 2026: DST starts Sunday 8 March at 02:00. Anchor the 8th at 02:30 local.
        $walk = $this->walk('2026-02-08 02:30:00', 'America/New_York', 3);
        $this->assertSame('2026-03-08 03:30:00', $walk[0]);   // 02:30 does not exist that day: shifted forward once...
        $this->assertSame('2026-04-08 02:30:00', $walk[1]);   // ...and back on the anchor time immediately: no drift
        $this->assertSame('2026-05-08 02:30:00', $walk[2]);
        $this->assertSame('2026-03-08 07:30:00', CalendarBillingAnchor::boundaryAfter(CarbonImmutable::parse('2026-02-08 02:30:00', 'America/New_York'), 8, '02:30:00', 'America/New_York')->utc()->format('Y-m-d H:i:s'));
    }

    public function test_dst_fall_back_keeps_the_local_time(): void
    {
        // New York 2026: DST ends Sunday 1 November at 02:00. Anchor the 1st at 01:30 local (an ambiguous hour).
        $walk = $this->walk('2026-10-01 01:30:00', 'America/New_York', 2);
        $this->assertSame('2026-11-01 01:30:00', $walk[0]);
        $this->assertSame('2026-12-01 01:30:00', $walk[1]);
    }

    public function test_a_southern_hemisphere_zone_with_dst(): void
    {
        $walk = $this->walk('2026-03-31 12:00:00', 'Australia/Sydney', 3);      // DST ends 5 April 2026 in Sydney
        $this->assertSame(['2026-04-30 12:00:00', '2026-05-31 12:00:00', '2026-06-30 12:00:00'], $walk);
    }

    public function test_a_boundary_is_always_strictly_after_the_start(): void
    {
        $start = CarbonImmutable::parse('2026-01-31 10:00:00', 'UTC');
        $this->assertTrue(CalendarBillingAnchor::boundaryAfter($start, 31, '10:00:00', 'UTC')->greaterThan($start));
        // A start that is already past this month's anchor still moves to next month.
        $this->assertSame('2026-02-15 09:00:00', $this->next('2026-01-20 12:00:00', 15, '09:00:00', 'UTC'));
    }

    public function test_anchor_of_reads_the_local_day_and_time(): void
    {
        $this->assertSame(['day' => 31, 'time' => '23:59:59'], CalendarBillingAnchor::anchorOf(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'), 'UTC'));
    }
}
