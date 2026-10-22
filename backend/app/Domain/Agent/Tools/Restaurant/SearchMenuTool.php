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
        $items = $this->catalog->search($context->businessId(), (string) $arguments['query'], null, 8);

        if ($items === []) {
            return ToolResult::notFound('No menu item matches this search. Use browse_menu to see everything that is offered.');
        }

        return ToolResult::ok(['items' => array_map([MenuPresenter::class, 'item'], $items)]);
    }
}
