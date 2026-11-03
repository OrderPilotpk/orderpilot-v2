<?php

namespace App\Domain\Agent\Tools;

use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;

class GetBusinessProfileTool implements AgentTool
{
    public function __construct(
        private readonly BusinessProfileService $profiles,
        private readonly BusinessOperatingHoursService $hours,
        private readonly BusinessPaymentMethodService $payments,
    ) {}

    public function name(): string
    {
        return 'get_business_profile';
    }

    public function description(): string
    {
        return 'Get the business\'s contact details, address, description, opening hours (including whether it is open right now) and accepted payment methods.';
    }

    public function parameters(): array
    {
        return ['type' => 'OBJECT', 'properties' => (object) []];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Read;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $business = $context->business;
        $profile = $this->profiles->resolve($business);
        $hours = $this->hours->resolve($business);
        $payments = $this->payments->resolve($business);

        $fields = ['name', 'description', 'tagline', 'phone', 'whatsapp_phone', 'email', 'address', 'city', 'area', 'currency'];
        $data = [];
        $missing = [];
        foreach ($fields as $field) {
            $value = $profile[$field] ?? null;
            if ($value === null || $value === '') {
                $missing[] = $field;
            } else {
                $data[$field] = $value;
            }
        }

        $data['opening_hours'] = [
            'open_now' => $hours['is_open'] ?? null,
            'current_local_time' => $hours['current_local_time'] ?? null,
            'today' => [
                'day' => $hours['current_day'] ?? null,
                'open' => $hours['today_open_time'] ?? null,
                'close' => $hours['today_close_time'] ?? null,
                'closed_all_day' => (bool) ($hours['is_closed_today'] ?? false),
            ],
            'weekly' => array_map(fn (array $d) => [
                'day' => $d['day'] ?? null,
                'open' => $d['open_time'] ?? null,
                'close' => $d['close_time'] ?? null,
                'closed' => (bool) ($d['is_closed'] ?? false),
            ], (array) ($hours['weekly_schedule'] ?? [])),
        ];
        if (($hours['status'] ?? null) === 'CONFIG_INVALID') {
            $data['opening_hours'] = ['status' => 'not_configured'];
        }

        $data['payment_methods'] = array_values(array_map(fn (array $m) => array_filter([
            'name' => $m['name'] ?? null,
            'details' => $m['details'] ?? null,
        ]), (array) ($payments['methods'] ?? [])));

        if ($missing !== []) {
            $data['not_configured'] = $missing;
        }

        return ToolResult::ok($data);
    }
}
