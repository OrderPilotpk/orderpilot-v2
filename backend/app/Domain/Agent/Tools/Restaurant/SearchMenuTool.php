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
        return 'Look up specific dishes or drinks on the menu: price, sizes, add-ons, ingredients and availability.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'query' => ['type' => 'STRING', 'description' => 'Dish, drink or ingredient name as the customer referred to it.', 'minLength' => 1, 'maxLength' => 120],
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

        if ($items === [] && $deals === []) {
            return ToolResult::notFound('Nothing on the menu matches this search. Use browse_menu to see everything that is offered.');
        }

        return ToolResult::ok(array_filter([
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
