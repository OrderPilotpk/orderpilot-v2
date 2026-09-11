<?php

namespace App\Domain\AI\Tools;

use App\Models\Business;

class BusinessInfoTool implements AiToolInterface
{
    public function getName(): string
    {
        return 'Business_Info';
    }

    public function getDescription(): string
    {
        return 'Get business profile, operating hours, opening and closing times, delivery fee, minimum order amount, and location.';
    }

    public function getParameters(): array
    {
        return [];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        if (!$businessId) {
            return ['error' => 'Missing business_id in tool context'];
        }

        $business = Business::with('hours')->find($businessId);
        if (!$business) {
            return ['error' => 'Business not found'];
        }

        $metadata = $business->metadata ?? [];
        $daysMap = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        $hours = $business->hours->map(function ($h) use ($daysMap) {
            $dayName = is_numeric($h->day_of_week) ? ($daysMap[(int) $h->day_of_week] ?? $h->day_of_week) : $h->day_of_week;
            return [
                'day' => $dayName,
                'open' => $h->open_time,
                'close' => $h->close_time,
                'is_closed' => (bool) $h->is_closed,
            ];
        })->values()->all();

        return [
            'name' => (string) $business->name,
            'phone' => (string) $business->phone,
            'currency' => (string) $business->currency,
            'delivery_fee' => (float) ($metadata['delivery_fee'] ?? 150.00),
            'min_order_amount' => (float) ($metadata['min_order_amount'] ?? 500.00),
            'tagline' => $metadata['tagline'] ?? null,
            'address' => $metadata['address'] ?? 'Clifton Block 4, Karachi',
            'operating_hours' => $hours,
        ];
    }
}
