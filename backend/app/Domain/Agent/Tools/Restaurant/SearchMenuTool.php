<?php

namespace App\Domain\Agent\Tools\Restaurant;

use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\Restaurant\Services\CatalogSearchService;

class SearchMenuTool implements AgentTool
{
    public function __construct(private readonly CatalogSearchService $catalog) {}

    public function name(): string
    {
        return 'search_menu';
    }

    public function description(): string
    {
        return 'Look up specific dishes, drinks or a menu category on the menu: price, sizes, add-ons, ingredients and availability.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'query' => ['type' => 'STRING', 'description' => 'Dish, drink, category or ingredient name as the customer referred to it.', 'minLength' => 1, 'maxLength' => 120],
            ],
            'required' => ['query'],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Read;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $query = trim((string) $arguments['query']);
        $items = $this->catalog->search($context->businessId(), $query, null, 8);
        $deals = $this->matchingDeals($context->businessId(), $query);
        $categories = array_map(fn (array $category) => [
            'category' => $category['name'],
            'items' => array_map([MenuPresenter::class, 'compactItem'], $category['items']),
        ], $this->catalog->searchCategories($context->businessId(), $query));

        if ($items === [] && $deals === [] && $categories === []) {
            return ToolResult::notFound(
                'No dish or category name matches this search. The menu categories are listed: offer them or check them with browse_menu before saying something is not on the menu.',
                ['menu_categories' => $this->catalog->categoryNames($context->businessId())],
            );
        }

        return ToolResult::ok(array_filter([
            'categories' => $categories ?: null,
            'items' => array_map([MenuPresenter::class, 'item'], $items) ?: null,
            'deals' => $deals ?: null,
        ]));
    }

    /** Deals whose name or description contains the query, in the shape browse_menu returns. */
    private function matchingDeals(string $businessId, string $query): array
    {
        $needle = mb_strtolower($query);
        $deals = [];
        foreach ((array) ($this->catalog->browse($businessId)['deal_groups'] ?? []) as $group) {
            foreach ((array) ($group['deals'] ?? []) as $deal) {
                $haystack = mb_strtolower(($deal['name'] ?? '').' '.($deal['description'] ?? ''));
                if ($needle !== '' && str_contains($haystack, $needle)) {
                    $deals[] = ['group' => $group['group_name']] + MenuPresenter::deal($deal);
                }
            }
        }

        return $deals;
    }
}
