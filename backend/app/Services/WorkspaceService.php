<?php

namespace App\Services;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\User;

class WorkspaceService
{
    public function getCurrentWorkspace(User $user): array
    {
        $business = CurrentBusinessResolver::get();

        $membership = $business->members()
            ->where('user_id', $user->id)
            ->first();

        $hours = $business->hours()
            ->orderBy('day_of_week')
            ->get();

        $whatsapp = $business->whatsappConnection;

        return [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'vertical' => $business->type->value,
            'business_type' => $business->type->value,
            'phone' => $business->phone,
            'currency' => $business->currency,
            'timezone' => $business->timezone,
            'capabilities' => $business->capabilities(),
            'role' => $membership?->role->value ?? 'operator',
            'whatsapp_status' => $whatsapp?->status ?? 'disconnected',
            'hours' => $hours->map(fn (BusinessHour $h) => [
                'day_of_week' => $h->day_of_week,
                'open_time' => $h->open_time,
                'close_time' => $h->close_time,
                'is_closed' => (bool) $h->is_closed,
            ]),
        ];
    }

    public function updateWorkspace(Business $business, array $data): Business
    {
        $business->update(array_filter([
            'name' => $data['name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'currency' => $data['currency'] ?? null,
            'timezone' => $data['timezone'] ?? null,
        ]));

        if (isset($data['hours']) && is_array($data['hours'])) {
            foreach ($data['hours'] as $hourData) {
                BusinessHour::updateOrCreate(
                    [
                        'business_id' => $business->id,
                        'day_of_week' => $hourData['day_of_week'],
                    ],
                    [
                        'open_time' => $hourData['open_time'] ?? '09:00:00',
                        'close_time' => $hourData['close_time'] ?? '22:00:00',
                        'is_closed' => $hourData['is_closed'] ?? false,
                    ]
                );
            }
        }

        return $business->fresh();
    }
}
