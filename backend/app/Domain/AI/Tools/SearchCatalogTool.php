<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\CatalogSearchService;

class SearchCatalogTool implements AiToolInterface
{
    public function __construct(
        private readonly CatalogSearchService $catalogService
    ) {}

    public function getName(): string
    {
        return 'Search_Catalog';
    }

    public function getDescription(): string
    {
        return 'Search the restaurant menu for food items, categories, variants, addons, and exact prices.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'query' => [
                    'type' => 'STRING',
                    'description' => 'Customer menu or item search query (e.g. <menu item>). Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
                'category' => [
                    'type' => 'STRING',
                    'description' => 'Optional category name filter',
                ],
            ],
            'required' => ['query'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        if (!$businessId) {
            return [
                'error' => 'Missing business_id in tool context',
                'items' => [],
            ];
        }

        $query = (string) ($args['query'] ?? '');
        $category = isset($args['category']) ? (string) $args['category'] : null;

        $items = $this->catalogService->search($businessId, $query, $category, 10);
        $addOns = $this->catalogService->searchAddOns($businessId, $query, 10);
        $ambiguity = $this->catalogService->detectAmbiguity($items, $query);

        $result = [
            'query' => $query,
            'count' => count($items) + count($addOns),
            'items' => $items,
        ];

        if ($ambiguity['is_ambiguous']) {
            $result['is_ambiguous'] = true;
            $result['ambiguous_candidates'] = $ambiguity['candidates'];
            $result['clarification_prompt'] = $ambiguity['prompt'];
        }

        if (!empty($addOns)) {
            $result['matching_add_ons'] = $addOns;
        }

        return $result;
    }
}
