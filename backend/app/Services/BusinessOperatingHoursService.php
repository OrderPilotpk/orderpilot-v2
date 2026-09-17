<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessHour;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeZone;
use Throwable;

class BusinessOperatingHoursService
{
    /**
     * Resolve the canonical operating hours and open/closed status for a business.
     */
    public function resolve(Business $business, ?CarbonInterface $now = null): array
    {
        $tz = !empty($business->timezone) ? $business->timezone : 'Asia/Karachi';
        try {
            new DateTimeZone($tz);
        } catch (Throwable) {
            $tz = 'Asia/Karachi';
        }

        $currentDateTime = $now ? Carbon::parse($now)->setTimezone($tz) : Carbon::now($tz);
        $dayOfWeek = (int) $currentDateTime->format('w'); // 0=Sunday..6=Saturday
        $dayName = $currentDateTime->format('l');
        $currentTimeFormatted = $currentDateTime->format('g:i A');
        $currentHourMin = $currentDateTime->format('H:i');

        $hoursCollection = $business->relationLoaded('hours')
            ? $business->hours
            : $business->hours()->orderBy('day_of_week')->get();

        $daysMap = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        $weeklySchedule = $hoursCollection->map(function ($h) use ($daysMap) {
            $dayIndex = (int) $h->day_of_week;
            $name = $daysMap[$dayIndex] ?? "Day {$dayIndex}";
            return [
                'day_of_week' => $dayIndex,
                'day' => $name,
                'open_time' => $h->open_time,
                'close_time' => $h->close_time,
                'is_closed' => (bool) $h->is_closed,
            ];
        })->values()->all();

        $hasUsableSchedule = $hoursCollection->isNotEmpty();
        $todayHour = $hoursCollection->first(fn($h) => (int) $h->day_of_week === $dayOfWeek);

        if ($hasUsableSchedule) {
            $source = 'business_hours';
            $isClosedToday = $todayHour ? (bool) $todayHour->is_closed : true;
            $todayOpen = null;
            $todayClose = null;
            $isOpen = false;

            if ($todayHour && !$todayHour->is_closed) {
                $openTs = strtotime($todayHour->open_time);
                $closeTs = strtotime($todayHour->close_time);

                $openHourMin = $openTs !== false ? date('H:i', $openTs) : '09:00';
                $closeHourMin = $closeTs !== false ? date('H:i', $closeTs) : '22:00';

                $todayOpen = $openTs !== false ? date('g:i A', $openTs) : $todayHour->open_time;
                $todayClose = $closeTs !== false ? date('g:i A', $closeTs) : $todayHour->close_time;

                $isOpen = $this->evaluateInterval($currentHourMin, $openHourMin, $closeHourMin);
            }

            // Check if yesterday had an overnight schedule extending into today's early hours
            if (!$isOpen) {
                $yesterdayDay = ($dayOfWeek + 6) % 7;
                $yesterdayHour = $hoursCollection->first(fn($h) => (int) $h->day_of_week === $yesterdayDay);

                if ($yesterdayHour && !$yesterdayHour->is_closed) {
                    $yOpenTs = strtotime($yesterdayHour->open_time);
                    $yCloseTs = strtotime($yesterdayHour->close_time);
                    if ($yOpenTs !== false && $yCloseTs !== false) {
                        $yOpenH = date('H:i', $yOpenTs);
                        $yCloseH = date('H:i', $yCloseTs);
                        if ($yOpenH > $yCloseH && $currentHourMin <= $yCloseH) {
                            $isOpen = true;
                        }
                    }
                }
            }

            return [
                'is_open' => (bool) $isOpen,
                'status' => $isOpen ? 'OPEN' : 'CLOSED',
                'status_text' => $isOpen ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)',
                'current_day' => $dayName,
                'day_of_week' => $dayOfWeek,
                'current_local_time' => $currentTimeFormatted,
                'today_open_time' => $todayOpen,
                'today_close_time' => $todayClose,
                'is_closed_today' => $isClosedToday,
                'source' => $source,
                'timezone' => $tz,
                'weekly_schedule' => $weeklySchedule,
            ];
        }

        // Fallback to metadata
        $source = 'metadata_fallback';
        $metadata = $business->metadata ?? [];
        $openingStr = $metadata['opening_time'] ?? '10:00 AM';
        $closingStr = $metadata['closing_time'] ?? '10:00 PM';

        $openTs = strtotime($openingStr);
        $closeTs = strtotime($closingStr);

        $openFormatted = $openTs !== false ? date('g:i A', $openTs) : $openingStr;
        $closeFormatted = $closeTs !== false ? date('g:i A', $closeTs) : $closingStr;

        if ($openTs === false || $closeTs === false) {
            $isOpen = true;
        } else {
            $openHourMin = date('H:i', $openTs);
            $closeHourMin = date('H:i', $closeTs);
            $isOpen = $this->evaluateInterval($currentHourMin, $openHourMin, $closeHourMin);
        }

        return [
            'is_open' => (bool) $isOpen,
            'status' => $isOpen ? 'OPEN' : 'CLOSED',
            'status_text' => $isOpen ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)',
            'current_day' => $dayName,
            'day_of_week' => $dayOfWeek,
            'current_local_time' => $currentTimeFormatted,
            'today_open_time' => $openFormatted,
            'today_close_time' => $closeFormatted,
            'is_closed_today' => false,
            'source' => $source,
            'timezone' => $tz,
            'weekly_schedule' => $weeklySchedule,
        ];
    }

    /**
     * Evaluate if a given HH:MM timestamp falls within [open, close], supporting overnight spans.
     */
    private function evaluateInterval(string $current, string $open, string $close): bool
    {
        if ($open < $close) {
            // Same-day operating window e.g. 09:00 to 22:00
            return ($current >= $open && $current <= $close);
        } elseif ($open > $close) {
            // Overnight operating window e.g. 18:00 to 02:00
            return ($current >= $open || $current <= $close);
        } else {
            // 24-hour operation e.g. 00:00 to 00:00
            return true;
        }
    }
}
