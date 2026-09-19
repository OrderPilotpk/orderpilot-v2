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

        if ($hasUsableSchedule) {
            $source = 'business_hours';
            $todayHour = $hoursCollection->first(fn($h) => (int) $h->day_of_week === $dayOfWeek);
            $isClosedToday = $todayHour ? (bool) $todayHour->is_closed : true;
            $todayOpen = null;
            $todayClose = null;
            $isOpen = false;
            $activeSourceDay = null;

            if ($todayHour && !$todayHour->is_closed) {
                $openTs = strtotime($todayHour->open_time);
                $closeTs = strtotime($todayHour->close_time);

                if ($openTs === false || $closeTs === false) {
                    return [
                        'is_open' => null,
                        'status' => 'CONFIG_INVALID',
                        'status_text' => 'CONFIGURATION ERROR (INVALID OPERATING HOURS)',
                        'current_day' => $dayName,
                        'day_of_week' => $dayOfWeek,
                        'current_local_time' => $currentTimeFormatted,
                        'today_open_time' => null,
                        'today_close_time' => null,
                        'is_closed_today' => $isClosedToday,
                        'source' => $source,
                        'timezone' => $tz,
                        'weekly_schedule' => $weeklySchedule,
                    ];
                }

                $openHourMin = date('H:i', $openTs);
                $closeHourMin = date('H:i', $closeTs);
                $todayOpen = date('g:i A', $openTs);
                $todayClose = date('g:i A', $closeTs);

                // Check today's interval starting today
                if ($openHourMin < $closeHourMin) {
                    // Same day daytime interval e.g. 09:00 -> 22:00
                    if ($currentHourMin >= $openHourMin && $currentHourMin <= $closeHourMin) {
                        $isOpen = true;
                        $activeSourceDay = $dayName;
                    }
                } elseif ($openHourMin > $closeHourMin) {
                    // Overnight interval starting today e.g. 18:00 -> 02:00
                    // Active today from openHourMin until 23:59
                    if ($currentHourMin >= $openHourMin) {
                        $isOpen = true;
                        $activeSourceDay = $dayName;
                    }
                } else {
                    // 24-hour operation
                    $isOpen = true;
                    $activeSourceDay = $dayName;
                }
            }

            // If not active in today's start, check yesterday's overnight interval extending into today's early morning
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
                            $activeSourceDay = $daysMap[$yesterdayDay] ?? 'Yesterday';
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
                'active_source_day' => $activeSourceDay,
            ];
        }

        // Backward compatibility migration fallback only if metadata explicitly exists
        $metadata = $business->metadata ?? [];
        if (!empty($metadata['opening_time']) && !empty($metadata['closing_time'])) {
            $source = 'metadata_fallback';
            $openingStr = $metadata['opening_time'];
            $closingStr = $metadata['closing_time'];

            $openTs = strtotime($openingStr);
            $closeTs = strtotime($closingStr);

            if ($openTs === false || $closeTs === false) {
                return [
                    'is_open' => null,
                    'status' => 'CONFIG_INVALID',
                    'status_text' => 'CONFIGURATION ERROR (INVALID OPERATING HOURS)',
                    'current_day' => $dayName,
                    'day_of_week' => $dayOfWeek,
                    'current_local_time' => $currentTimeFormatted,
                    'today_open_time' => null,
                    'today_close_time' => null,
                    'is_closed_today' => false,
                    'source' => $source,
                    'timezone' => $tz,
                    'weekly_schedule' => [],
                ];
            }

            $openHourMin = date('H:i', $openTs);
            $closeHourMin = date('H:i', $closeTs);
            $openFormatted = date('g:i A', $openTs);
            $closeFormatted = date('g:i A', $closeTs);

            $isOpen = false;
            if ($openHourMin < $closeHourMin) {
                $isOpen = ($currentHourMin >= $openHourMin && $currentHourMin <= $closeHourMin);
            } elseif ($openHourMin > $closeHourMin) {
                $isOpen = ($currentHourMin >= $openHourMin || $currentHourMin <= $closeHourMin);
            } else {
                $isOpen = true;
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
                'weekly_schedule' => [],
            ];
        }

        // Unconfigured schedule remains strictly unknown
        return [
            'is_open' => null,
            'status' => 'NOT_CONFIGURED',
            'status_text' => 'OPERATING HOURS NOT CONFIGURED',
            'current_day' => $dayName,
            'day_of_week' => $dayOfWeek,
            'current_local_time' => $currentTimeFormatted,
            'today_open_time' => null,
            'today_close_time' => null,
            'is_closed_today' => false,
            'source' => 'not_configured',
            'timezone' => $tz,
            'weekly_schedule' => [],
        ];
    }
}
