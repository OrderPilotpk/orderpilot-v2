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
        return 'Browse the restaurant menu and available categories/items when the customer asks for the menu, what is available, or general offerings (e.g. "menu dikhao", "menu me kya hai", "what do you have"). Do not use for specific search terms.';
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
