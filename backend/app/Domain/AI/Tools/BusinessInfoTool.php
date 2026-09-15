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

        $defaultZones = [
            [
                'name' => 'Latifabad (Units 1-12)',
                'fee' => 100,
                'min_order' => 500,
            ],
            [
                'name' => 'Qasimabad & Wadhu Wah',
                'fee' => 150,
                'min_order' => 700,
            ],
            [
                'name' => 'Auto Bhan & Saddar',
                'fee' => 120,
                'min_order' => 500,
            ],
        ];

        $paymentSettings = $metadata['payment_settings'] ?? null;
        $enabledMethods = [];

        if (is_array($paymentSettings)) {
            if (!empty($paymentSettings['cod_enabled'])) {
                $enabledMethods[] = [
                    'method' => 'Cash on Delivery (COD)',
                    'code' => 'cod',
                    'details' => 'Pay cash upon delivery.',
                ];
            }
            if (!empty($paymentSettings['jazzcash']['enabled'])) {
                $enabledMethods[] = [
                    'method' => 'JazzCash',
                    'code' => 'jazzcash',
                    'account_title' => $paymentSettings['jazzcash']['account_title'] ?? null,
                    'account_number' => $paymentSettings['jazzcash']['account_number'] ?? null,
                ];
            }
            if (!empty($paymentSettings['easypaisa']['enabled'])) {
                $enabledMethods[] = [
                    'method' => 'EasyPaisa',
                    'code' => 'easypaisa',
                    'account_title' => $paymentSettings['easypaisa']['account_title'] ?? null,
                    'account_number' => $paymentSettings['easypaisa']['account_number'] ?? null,
                ];
            }
            if (!empty($paymentSettings['bank_transfer']['enabled'])) {
                $enabledMethods[] = [
                    'method' => 'Bank Transfer',
                    'code' => 'bank_transfer',
                    'bank_name' => $paymentSettings['bank_transfer']['bank_name'] ?? null,
                    'account_title' => $paymentSettings['bank_transfer']['account_title'] ?? null,
                    'account_number' => $paymentSettings['bank_transfer']['account_number'] ?? null,
                    'iban' => $paymentSettings['bank_transfer']['iban'] ?? null,
                ];
            }
        } else {
            // Default backward compatibility fallback
            $enabledMethods[] = [
                'method' => 'Cash on Delivery (COD)',
                'code' => 'cod',
                'details' => 'Pay cash upon delivery.',
            ];
        }

        return [
            'name' => (string) $business->name,
            'phone' => (string) $business->phone,
            'whatsapp_phone' => (string) ($metadata['whatsapp_phone'] ?? $business->phone),
            'email' => (string) ($metadata['email'] ?? 'contact@orderpilot.pk'),
            'description' => $metadata['description'] ?? null,
            'opening_time' => $this->format12Hour($metadata['opening_time'] ?? null, '10:00 AM'),
            'closing_time' => $this->format12Hour($metadata['closing_time'] ?? null, '10:00 PM'),
            'currency' => (string) $business->currency,
            'default_delivery_fee' => (float) ($metadata['delivery_fee'] ?? 0.00),
            'delivery_fee' => (float) ($metadata['delivery_fee'] ?? 0.00),
            'delivery_policy' => 'Delivery fee depends on customer delivery area/address. Ask customer for their area/address first before quoting delivery fee.',
            'min_order_amount' => (float) ($metadata['min_order_amount'] ?? 500.00),
            'delivery_zones' => $metadata['delivery_zones'] ?? [],
            'tagline' => $metadata['tagline'] ?? null,
            'address' => $metadata['address'] ?? 'Latifabad Unit 7, Hyderabad',
            'city' => $metadata['city'] ?? 'Hyderabad',
            'area' => $metadata['area'] ?? 'Latifabad',
            'payment_methods' => $enabledMethods,
            'payment_instructions' => !empty($paymentSettings['instructions']) ? $paymentSettings['instructions'] : null,
            'receipt_required' => !empty($paymentSettings['receipt_required']),
            'operating_hours' => $hours,
        ];
    }

    private function format12Hour(?string $timeStr, string $default): string
    {
        if (!$timeStr) {
            return $default;
        }
        $trimmed = trim($timeStr);
        if (preg_match('/am|pm/i', $trimmed)) {
            return strtoupper($trimmed);
        }
        $timestamp = strtotime($trimmed);
        if ($timestamp !== false) {
            return date('g:i A', $timestamp);
        }
        return $trimmed;
    }
}
