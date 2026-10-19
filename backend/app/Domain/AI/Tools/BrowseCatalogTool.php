<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\CatalogSearchService;

class BrowseCatalogTool implements AiToolInterface
{
    public function __construct(
        private readonly CatalogSearchService $catalogService
    ) {}

    public function getName(): string
    {
        return 'Browse_Catalog';
    }

    public function getDescription(): string
    {
        return 'Browse available menu items and deals. Set send_menu_flyers to true only when the customer asks to receive or see the full menu or flyer. Leave it false for recommendations, availability questions, counts, or ordering actions.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'category' => [
                    'type' => 'STRING',
                    'description' => 'Optional category filter if customer asks for a specific section. Leave empty to browse whole menu. Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
                'send_menu_flyers' => [
                    'type' => 'BOOLEAN',
                    'description' => 'Whether the customer explicitly requested the menu flyers as WhatsApp media. Use false for informational browsing and recommendations.',
                ],
            ],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        if (!$businessId) {
            return ['error' => 'Missing business_id in tool context'];
        }

        $category = isset($args['category']) && trim((string) $args['category']) !== ''
            ? trim((string) $args['category'])
            : null;

        return $this->catalogService->browse($businessId, $category);
    }
}
