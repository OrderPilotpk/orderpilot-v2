<?php

namespace App\Domain\AI\Tools;

use App\Models\Business;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;

class BusinessInfoTool implements AiToolInterface
{
    public function __construct(
        private readonly BusinessProfileService $profileService = new BusinessProfileService(),
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService(),
        private readonly BusinessPaymentMethodService $paymentMethodService = new BusinessPaymentMethodService()
    ) {}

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

        return $this->profileService->getAuthoritativeBusinessInfo($business);
    }
}

