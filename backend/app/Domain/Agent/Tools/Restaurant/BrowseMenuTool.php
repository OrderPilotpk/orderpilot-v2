<?php

namespace App\Domain\Agent\Tools\Restaurant;

use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\Restaurant\Services\CatalogSearchService;

class BrowseMenuTool implements AgentTool
{
    public function __construct(private readonly CatalogSearchService $catalog) {}

    public function name(): string
    {
        return 'browse_menu';
    }

    public function description(): string
    {
        return 'Get the full menu grouped by category, plus combo deals. Optionally limit to one category.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'category' => ['type' => 'STRING', 'description' => 'Optional menu category name.', 'maxLength' => 80],
            ],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Read;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $category = isset($arguments['category']) && trim((string) $arguments['category']) !== '' ? trim((string) $arguments['category']) : null;
        $menu = $this->catalog->browse($context->businessId(), $category);

        if (($menu['catalog_status'] ?? null) === 'empty') {
            return ToolResult::notConfigured('The menu has no available items or deals right now.');
        }

        $deals = [];
        foreach ((array) ($menu['deal_groups'] ?? []) as $group) {
            foreach ((array) ($group['deals'] ?? []) as $deal) {
                $deals[] = ['group' => $group['group_name']] + MenuPresenter::deal($deal);
            }
        }

        return ToolResult::ok([
            'categories' => array_map(fn (array $c) => [
                'name' => $c['name'],
                'items' => array_map([MenuPresenter::class, 'item'], (array) ($c['items'] ?? [])),
            ], (array) ($menu['categories'] ?? [])),
            'deals' => $deals,
        ]);
    }
}
