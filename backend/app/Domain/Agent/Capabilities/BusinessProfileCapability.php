<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\GetBusinessProfileTool;
use App\Models\Business;

class BusinessProfileCapability implements Capability
{
    public function __construct(private readonly GetBusinessProfileTool $tool) {}

    public function key(): string
    {
        return 'business_profile';
    }

    public function appliesTo(Business $business): bool
    {
        return true;
    }

    public function tools(Business $business): array
    {
        return [$this->tool];
    }

    public function guidance(Business $business): string
    {
        return 'Use get_business_profile for contact details, address, opening hours and accepted payment methods.';
    }
}
