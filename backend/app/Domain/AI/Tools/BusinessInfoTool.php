<?php

namespace App\Domain\AI\Tools;

use App\Models\Business;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;
use App\Services\DeliveryZoneService;

class BusinessInfoTool implements AiToolInterface
{
    public function __construct(
        private readonly BusinessProfileService $profileService = new BusinessProfileService,
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService,
        private readonly BusinessPaymentMethodService $paymentMethodService = new BusinessPaymentMethodService,
        private readonly DeliveryZoneService $deliveryZoneService = new DeliveryZoneService
    ) {}

    public function getName(): string
    {
        return 'Business_Info';
    }

    public function getDescription(): string
    {
        return 'Get canonical business operational truth: operating hours, opening and closing times, live payment method status (cash on delivery, bank transfer, JazzCash), delivery coverage, delivery zones, and calculate exact delivery fee quotes for customer areas. NOTE: Business_Info provides delivery coverage and fees only; it does NOT provide delivery duration or ETA estimates.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'area' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer delivery area, neighborhood, or sector (e.g. "Latifabad", "Qasimabad", "Saddar") to calculate the canonical delivery fee quote and minimum order requirement.',
                ],
            ],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        if (! $businessId) {
            return ['error' => 'Missing business_id in tool context'];
        }

        $business = Business::with('hours')->find($businessId);
        if (! $business) {
            return ['error' => 'Business not found'];
        }

        $info = $this->profileService->getAuthoritativeBusinessInfo($business);

        $area = $args['area'] ?? $context['customer_area'] ?? null;
        if (! empty($area)) {
            $quote = $this->deliveryZoneService->quote($business, (string) $area);
            $info['delivery_quote'] = $quote;
            $info['queried_area'] = (string) $area;
            $info['area_delivery_fee'] = $quote['fee'];
            $info['area_delivery_status'] = $quote['status'];
            $info['area_matched_zone'] = $quote['matched_zone_name'];
        }

        return $info;
    }
}
