<?php

namespace App\Domain\CommercialBilling\Plans;

/**
 * The only usage limits a plan may carry (spec §7.4). A key is registered together with its metering, enforcement, tests and copy,
 * and `selectable` is set in that same change: until then a plan cannot carry it. Nothing is ever advertised as unlimited, and the
 * platform safety limit always stays as a floor (effective limit = min(platform, plan)).
 */
final class LimitCatalog
{
    /**
     * @var array<string, array{label: string, description: string, unit: string, min: int, max: int, selectable: bool}>
     */
    public const LIMITS = [
        'ai_daily_runs' => [
            'label' => 'AI assistant replies per day',
            'description' => 'How many AI assistant runs a restaurant may use each day (the day ends at midnight in the restaurant\'s time zone). Each started bot turn counts, including failed turns and retries; a refused turn does not. The platform safety limit still applies.',
            'unit' => 'runs per day',
            'min' => 1,
            'max' => 100000,
            'selectable' => true,
        ],
    ];

    public static function known(string $key): bool
    {
        return isset(self::LIMITS[$key]);
    }

    public static function isSelectable(string $key): bool
    {
        return (self::LIMITS[$key]['selectable'] ?? false) === true;
    }

    /** @return list<string> */
    public static function selectableKeys(): array
    {
        return array_values(array_filter(array_keys(self::LIMITS), fn (string $k) => self::isSelectable($k)));
    }

    /** Whether the value is an integer within the registered bounds. */
    public static function validValue(string $key, mixed $value): bool
    {
        if (! self::known($key) || ! is_int($value)) {
            return false;
        }

        return $value >= self::LIMITS[$key]['min'] && $value <= self::LIMITS[$key]['max'];
    }
}
