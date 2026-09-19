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
                ];
            }

            public function getSystemInstructions(Business $business, array $extra = []): string
            {
                $operatingStatus = $extra['operating_status'] ?? [];
                $openingFormatted = $operatingStatus['today_open_time'] ?? (!empty($operatingStatus['is_closed_today']) ? 'Closed Today' : null);
                $closingFormatted = $operatingStatus['today_close_time'] ?? (!empty($operatingStatus['is_closed_today']) ? 'Closed Today' : null);

                $hoursNotice = ($openingFormatted && $closingFormatted)
                    ? "Hamari operating timing {$openingFormatted} se {$closingFormatted} tak hai."
                    : "Hamare operating hours jald update hon ge.";

                return <<<PROMPT
UNIVERSAL BUSINESS CAPABILITIES:
- Business Profile & Contact Info: Use Business_Info for operating hours, address, phone number, and business details. Structured Business_Info operating hours are canonical and authoritative (RAG/FAQs cannot override structured hours).
- FAQs & Knowledge: Use Search_Knowledge to answer customer questions regarding services, policies, and general inquiries.

AFTER-HOURS INSTRUCTIONS:
- If Business Status Right Now is CLOSED (OUT OF OPERATING HOURS):
  Offer: 'Maazrat! Hamara business abhi closed hai. {$hoursNotice} Aap apna message chhor dein, open hone par hamari team aap se rabta karegi.'
PROMPT;
            }
        };
    }
}

