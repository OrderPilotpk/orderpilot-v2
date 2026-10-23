<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\RequestStaffFollowUpTool;
use App\Models\Business;

class StaffFollowUpCapability implements Capability
{
    public function __construct(private readonly RequestStaffFollowUpTool $tool) {}

    public function key(): string
    {
        return 'staff_follow_up';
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
        return 'Use request_staff_follow_up when the customer asks to speak to a person, or wants something you cannot provide. Tell the customer the team will follow up; never promise a time.';
    }
}
