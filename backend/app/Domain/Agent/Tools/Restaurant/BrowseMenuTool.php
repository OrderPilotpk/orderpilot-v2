<?php

namespace App\Domain\Agent\Tools\Restaurant;

use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\Restaurant\Services\CatalogSearchService;
use Illuminate\Support\Facades\Config;

/**
 * Menu browsing within the kernel's tool-result size limit. Each result is the
 * most detailed form that fits, measured exactly as the kernel measures it:
 * the general menu lists items compactly (IDs, prices, sizes); a category
 * returns full details. When even that does not fit, the result says so
 * explicitly ("complete": false) and lists what it can, never truncated text.
 */
class BrowseMenuTool implements AgentTool
{
    public function __construct(private readonly CatalogSearchService $catalog) {}

    public function name(): string
    {
        return 'browse_menu';
    }

    public function description(): string
    {
        return 'Without a category: the whole menu by category with item IDs, prices and sizes, plus combo deals. With a category: that category\'s items in full detail (descriptions, ingredients, add-ons with prices).';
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

        $categories = (array) ($menu['categories'] ?? []);
        $deals = [];
        foreach ((array) ($menu['deal_groups'] ?? []) as $group) {
            foreach ((array) ($group['deals'] ?? []) as $deal) {
                $deals[] = $deal;
            }
        }

        // Most detailed first. A category asks for detail; the general menu starts compact.
        $forms = $category !== null ? ['full', 'compact', 'names'] : ['compact', 'names'];
        foreach ($forms as $form) {
            $result = ToolResult::ok($this->listing($categories, $deals, $form, true));
            if ($this->fits($result)) {
                return $result;
            }
        }

        // Too large to list item by item: category names with their true sizes.
        $summary = ToolResult::ok($this->listing($categories, $deals, 'counts', false));

        return $this->fits($summary)
            ? $summary
            : ToolResult::ok($this->listing($categories, [], 'counts', false) + ['deal_count' => count($deals)]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @param  array<int, array<string, mixed>>  $deals
     */
    private function listing(array $categories, array $deals, string $form, bool $complete): array
    {
        $present = match ($form) {
            'full' => [MenuPresenter::class, 'item'],
            'compact' => [MenuPresenter::class, 'compactItem'],
            'names' => fn (array $item) => ['name' => $item['name'] ?? null, 'price' => $item['price'] ?? null],
            default => null,
        };
        $itemsComplete = in_array($form, ['full', 'compact'], true);

        return [
            'complete' => $complete && $itemsComplete,
            'note' => match (true) {
                $form === 'full' => 'All listed items are available.',
                $itemsComplete => 'All listed items are available. Descriptions, ingredients and add-on prices: browse_menu with a category, or search_menu for a dish.',
                $form === 'names' => 'Names and prices only, to fit the whole menu. Item IDs, sizes and add-ons: browse_menu with a category, or search_menu for a dish.',
                default => 'The menu is too long to list in one result. Its categories and item counts are below; call browse_menu with a category to see its items, sizes, IDs and add-ons, or search_menu for a dish.',
            },
            'categories' => array_map(fn (array $c) => array_filter([
                'name' => $c['name'],
                'item_count' => count((array) ($c['items'] ?? [])),
                'items' => $present ? array_map($present, (array) ($c['items'] ?? [])) : null,
            ], fn ($v) => $v !== null), $categories),
            'deals' => array_map([MenuPresenter::class, 'compactDeal'], $deals),
        ];
    }

    /** Same measure as AgentKernel::boundedPayload, so a result that fits here reaches the model. */
    private function fits(ToolResult $result): bool
    {
        return strlen((string) json_encode($result->forModel(), JSON_UNESCAPED_UNICODE)) <= (int) Config::get('agent.kernel.max_tool_result_chars', 12000);
    }
}
