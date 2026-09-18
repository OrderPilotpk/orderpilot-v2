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
        $metadata = $business->metadata ?? [];

        $defaultZones = [
            [
                'id' => 'zone_1',
                'name' => 'Latifabad (Units 1-12)',
                'keywords' => ['latifabad', 'unit 1', 'unit 2', 'unit 3', 'unit 4', 'unit 5', 'unit 6', 'unit 7', 'unit 8', 'unit 9', 'unit 10', 'unit 11', 'unit 12'],
                'fee' => 100,
                'min_order' => 500,
            ],
            [
                'id' => 'zone_2',
                'name' => 'Qasimabad & Wadhu Wah',
                'keywords' => ['qasimabad', 'wadhu wah', 'nasim nagar', 'citizen colony'],
                'fee' => 150,
                'min_order' => 700,
            ],
            [
                'id' => 'zone_3',
                'name' => 'Auto Bhan & Saddar',
                'keywords' => ['auto bhan', 'saddar', 'cantt', 'thandi sarak'],
                'fee' => 120,
                'min_order' => 500,
            ],
        ];

        return [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'vertical' => $business->type->value,
            'business_type' => $business->type->value,
            'phone' => $business->phone,
            'whatsapp_phone' => $metadata['whatsapp_phone'] ?? $business->phone,
            'email' => $metadata['email'] ?? $user->email ?? 'contact@orderpilot.pk',
            'description' => $metadata['description'] ?? "{$business->name} - Quality services and customer assistance.",
            'opening_time' => $metadata['opening_time'] ?? '10:00',
            'closing_time' => $metadata['closing_time'] ?? '22:00',
            'currency' => $business->currency,
            'timezone' => $business->timezone,
            'logo_url' => $metadata['logo_url'] ?? null,
            'capabilities' => $business->capabilities(),
            'features' => [
                'broadcast' => $business->hasFeature('broadcast'),
                'analytics' => $business->hasFeature('analytics'),
                'ai_bot' => $business->hasFeature('ai_bot'),
                'baileys_gateway' => $business->hasFeature('baileys_gateway'),
                'meta_cloud_api' => $business->hasFeature('meta_cloud_api'),
                'whatsapp_gateway' => $business->hasFeature('baileys_gateway') || $business->hasFeature('meta_cloud_api'),
                'catalog_sync' => $business->hasFeature('catalog_sync'),
                'order_placement' => $business->hasFeature('order_placement'),
                'voice_ordering' => $business->hasFeature('voice_ordering'),
            ],
            'role' => $membership?->role->value ?? 'operator',
            'whatsapp_status' => $whatsapp?->status ?? 'disconnected',
            'address' => $metadata['address'] ?? 'Latifabad Unit 7, Hyderabad',
            'city' => $metadata['city'] ?? 'Hyderabad',
            'area' => $metadata['area'] ?? 'Latifabad',
            'delivery_fee' => (float) ($metadata['delivery_fee'] ?? 0.00),
            'min_order' => (float) ($metadata['min_order_amount'] ?? $metadata['min_order'] ?? 500.00),
            'payment_methods' => $metadata['payment_methods'] ?? ['cod', 'jazzcash', 'easypaisa'],
            'payment_settings' => array_replace_recursive([
                'cod_enabled' => true,
                'jazzcash' => [
                    'enabled' => false,
                    'account_title' => '',
                    'account_number' => '',
                ],
                'easypaisa' => [
                    'enabled' => false,
                    'account_title' => '',
                    'account_number' => '',
                ],
                'bank_transfer' => [
                    'enabled' => false,
                    'bank_name' => '',
                    'account_title' => '',
                    'account_number' => '',
                    'iban' => '',
                ],
                'receipt_required' => false,
                'instructions' => '',
            ], $metadata['payment_settings'] ?? []),
            'ai_instructions' => $metadata['ai_instructions'] ?? "Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item or variant.\nConfirm delivery address before asking for order confirmation.",
            'delivery_zones' => $metadata['delivery_zones'] ?? $defaultZones,
            'ai_reply_style' => $metadata['ai_reply_style'] ?? 'friendly',
            'ai_response_length' => $metadata['ai_response_length'] ?? 'balanced',
            'ai_languages' => $metadata['ai_languages'] ?? ['english' => true, 'urdu' => false, 'romanUrdu' => true],
            'ai_active' => (bool) ($metadata['ai_active'] ?? true),
            'allow_human_takeover' => (bool) ($metadata['allow_human_takeover'] ?? true),
            'fallback_message' => $metadata['fallback_message'] ?? 'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.',
            'hours' => $hours->map(fn (BusinessHour $h) => [
                'day_of_week' => (int) $h->day_of_week,
                'open_time' => $h->open_time,
                'close_time' => $h->close_time,
                'is_closed' => (bool) $h->is_closed,
            ]),
        ];
    }

    public function updateWorkspace(Business $business, array $data): Business
    {
        $fillables = array_filter([
            'name' => $data['name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'currency' => $data['currency'] ?? null,
            'timezone' => $data['timezone'] ?? null,
        ]);

        if (!empty($fillables)) {
            $business->update($fillables);
        }

        $currentMeta = $business->metadata ?? [];
        $updatedMeta = $currentMeta;

        if (array_key_exists('whatsapp_phone', $data)) $updatedMeta['whatsapp_phone'] = $data['whatsapp_phone'];
        if (array_key_exists('email', $data)) $updatedMeta['email'] = $data['email'];
        if (array_key_exists('description', $data)) $updatedMeta['description'] = $data['description'];
        if (array_key_exists('opening_time', $data)) $updatedMeta['opening_time'] = $data['opening_time'];
        if (array_key_exists('closing_time', $data)) $updatedMeta['closing_time'] = $data['closing_time'];
        if (array_key_exists('address', $data)) $updatedMeta['address'] = $data['address'];
        if (array_key_exists('city', $data)) $updatedMeta['city'] = $data['city'];
        if (array_key_exists('area', $data)) $updatedMeta['area'] = $data['area'];
        if (array_key_exists('delivery_fee', $data)) $updatedMeta['delivery_fee'] = (float) $data['delivery_fee'];
        if (array_key_exists('min_order', $data)) $updatedMeta['min_order_amount'] = (float) $data['min_order'];
        if (array_key_exists('payment_methods', $data)) $updatedMeta['payment_methods'] = $data['payment_methods'];
        if (array_key_exists('payment_settings', $data)) $updatedMeta['payment_settings'] = $data['payment_settings'];
        if (array_key_exists('ai_instructions', $data)) $updatedMeta['ai_instructions'] = $data['ai_instructions'];
        if (array_key_exists('delivery_zones', $data)) $updatedMeta['delivery_zones'] = $data['delivery_zones'];
        if (array_key_exists('ai_reply_style', $data)) $updatedMeta['ai_reply_style'] = $data['ai_reply_style'];
        if (array_key_exists('ai_response_length', $data)) $updatedMeta['ai_response_length'] = $data['ai_response_length'];
        if (array_key_exists('ai_languages', $data)) $updatedMeta['ai_languages'] = $data['ai_languages'];
        if (array_key_exists('ai_active', $data)) $updatedMeta['ai_active'] = (bool) $data['ai_active'];
        if (array_key_exists('allow_human_takeover', $data)) $updatedMeta['allow_human_takeover'] = (bool) $data['allow_human_takeover'];
        if (array_key_exists('fallback_message', $data)) $updatedMeta['fallback_message'] = $data['fallback_message'];
        if (array_key_exists('logo_url', $data)) $updatedMeta['logo_url'] = $data['logo_url'];

        $business->update(['metadata' => $updatedMeta]);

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
