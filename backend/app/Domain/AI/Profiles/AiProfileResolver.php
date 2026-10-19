<?php

namespace App\Domain\AI\Profiles;

use App\Enums\BusinessType;
use App\Models\Business;

class AiProfileResolver
{
    public function __construct(
        private readonly RestaurantAiProfile $restaurantProfile
    ) {}

    public function resolve(Business $business): AiProfileInterface
    {
        $type = $business->type instanceof BusinessType
            ? $business->type
            : (is_string($business->type) ? BusinessType::tryFrom($business->type) : null);

        if ($type === BusinessType::RESTAURANT) {
            return $this->restaurantProfile;
        }

        // Return a clean fallback/universal profile for non-restaurant businesses
        return new class implements AiProfileInterface {
            public function getKey(): string
            {
                return 'universal';
            }

            public function getAllowedTools(Business $business): array
            {
                return [
                    'Business_Info',
                    'Search_Knowledge',
                    'Reset_Session',
                    'Set_Customer_Name',
                ];
            }

            public function getSystemInstructions(Business $business, array $extra = []): string
            {
                return <<<PROMPT
UNIVERSAL BUSINESS CAPABILITIES:
- Business Profile & Contact Info: Use Business_Info for operating hours, address, phone number, and business details. Structured Business_Info operating hours are canonical and authoritative (RAG/FAQs cannot override structured hours).
- FAQs & Knowledge: Use Search_Knowledge to answer customer questions regarding services, policies, and general inquiries.
- Customer Name: If the customer clearly introduces themselves or corrects their name, call Set_Customer_Name with the exact name they supplied. Never infer a name from a casual statement; write any acknowledgement yourself.
- Fresh Start: If the customer clearly asks to discard the current chat context and start fresh, call Reset_Session with an exact span of their message as reset_evidence. Do not decide this from an isolated keyword; write the acknowledgement yourself.

AFTER-HOURS INSTRUCTIONS:
- If Business Status Right Now is CLOSED, explain that the business is closed in your own words. Use only the configured operating-hours facts; do not invent a reopening time. Invite the customer to leave a message for the team.
PROMPT;
            }
        };
    }
}

