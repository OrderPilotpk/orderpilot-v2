<?php

namespace App\Services;

use App\Models\Business;

class BusinessProfileService
{
    public function __construct(
        private readonly ?BusinessOperatingHoursService $operatingHoursService = null,
        private readonly ?BusinessPaymentMethodService $paymentMethodService = null
    ) {}

    /**
     * Resolve the authoritative business profile representation.
     * Guaranteed never to return fake fallback addresses, emails, fees, or cities.
     */
    public function resolve(Business $business): array
    {
        $metadata = $business->metadata ?? [];

        $vertical = $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant');

        $email = !empty($metadata['email']) ? (string) $metadata['email'] : (!empty($business->email) ? (string) $business->email : null);
        $phone = !empty($business->phone) ? (string) $business->phone : null;
        $whatsappPhone = !empty($metadata['whatsapp_phone']) ? (string) $metadata['whatsapp_phone'] : $phone;

        $address = !empty($metadata['address']) ? (string) $metadata['address'] : null;
        $city = !empty($metadata['city']) ? (string) $metadata['city'] : null;
        $area = !empty($metadata['area']) ? (string) $metadata['area'] : null;
        $description = !empty($metadata['description']) ? (string) $metadata['description'] : null;
        $tagline = !empty($metadata['tagline']) ? (string) $metadata['tagline'] : null;
        $logoUrl = !empty($metadata['logo_url']) ? (string) $metadata['logo_url'] : null;
        $bannerUrl = !empty($metadata['banner_url']) ? (string) $metadata['banner_url'] : null;

        $deliveryFee = isset($metadata['delivery_fee']) && $metadata['delivery_fee'] !== ''
            ? (float) $metadata['delivery_fee']
            : null;

        $minOrder = isset($metadata['min_order_amount']) && $metadata['min_order_amount'] !== ''
            ? (float) $metadata['min_order_amount']
            : (isset($metadata['min_order']) && $metadata['min_order'] !== '' ? (float) $metadata['min_order'] : null);

        $deliveryZones = isset($metadata['delivery_zones']) && is_array($metadata['delivery_zones'])
            ? $metadata['delivery_zones']
            : [];

        return [
            'id' => (string) $business->id,
            'name' => (string) $business->name,
            'slug' => (string) $business->slug,
            'vertical' => $vertical,
            'phone' => $phone,
            'whatsapp_phone' => $whatsappPhone,
            'email' => $email,
            'address' => $address,
            'city' => $city,
            'area' => $area,
            'description' => $description,
            'tagline' => $tagline,
            'logo_url' => $logoUrl,
            'banner_url' => $bannerUrl,
            'currency' => (string) ($business->currency ?? 'PKR'),
            'timezone' => (string) ($business->timezone ?? 'Asia/Karachi'),
            'delivery_fee' => $deliveryFee,
            'min_order' => $minOrder,
            'delivery_zones' => $deliveryZones,
        ];
    }

    /**
     * Canonical single source of truth for Native Business_Info tool and business profile information.
     */
    public function getAuthoritativeBusinessInfo(Business $business): array
    {
        $profile = $this->resolve($business);
        $hoursService = $this->operatingHoursService ?? new BusinessOperatingHoursService();
        $paymentService = $this->paymentMethodService ?? new BusinessPaymentMethodService();

        $operatingStatus = $hoursService->resolve($business);
        $paymentResolution = $paymentService->resolve($business);
        $enabledMethods = $paymentResolution['methods'];

        $deliveryPolicy = 'not_configured';
        if (!empty($profile['delivery_zones'])) {
            $deliveryPolicy = 'zone_based';
        } elseif ($profile['delivery_fee'] !== null) {
            $deliveryPolicy = 'fixed';
        }

        $metadata = $business->metadata ?? [];

        return [
            'business_id' => $profile['id'],
            'name' => $profile['name'],
            'slug' => $profile['slug'],
            'vertical' => $profile['vertical'],
            'type' => $profile['vertical'],
            'phone' => $profile['phone'],
            'whatsapp_phone' => $profile['whatsapp_phone'],
            'email' => $profile['email'],
            'description' => $profile['description'],
            'tagline' => $profile['tagline'],
            'address' => $profile['address'],
            'city' => $profile['city'],
            'area' => $profile['area'],
            'currency' => $profile['currency'],
            'timezone' => $profile['timezone'],
            'default_delivery_fee' => $profile['delivery_fee'],
            'base_delivery_fee' => $profile['delivery_fee'],
            'delivery_fee' => $profile['delivery_fee'],
            'min_order_amount' => $profile['min_order'],
            'delivery_zones' => $profile['delivery_zones'],
            'delivery_policy' => $deliveryPolicy,
            'opening_time' => $operatingStatus['today_open_time'],
            'closing_time' => $operatingStatus['today_close_time'],
            'is_open' => $operatingStatus['is_open'],
            'is_closed_today' => (bool) ($operatingStatus['is_closed_today'] ?? false),
            'today_open_time' => $operatingStatus['today_open_time'],
            'today_close_time' => $operatingStatus['today_close_time'],
            'operating_status' => $operatingStatus['status_text'],
            'operating_hours_source' => $operatingStatus['source'],
            'payment_status' => $paymentResolution['status'],
            'payment_methods' => $enabledMethods,
            'default_payment_method' => $paymentResolution['default_payment_method'],
            'payment_instructions' => $paymentResolution['instructions'],
            'receipt_required' => collect($enabledMethods)->contains(fn ($m) => ! empty($m['requires_receipt'])),
            'operating_hours' => $operatingStatus['weekly_schedule'] ?? [],
            'instructions' => $metadata['ai_instructions'] ?? null,
        ];
    }
}

