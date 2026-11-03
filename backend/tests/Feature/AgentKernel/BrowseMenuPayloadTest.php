<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Tools\Restaurant\BrowseMenuTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiToolCall;
use App\Models\Business;
use App\Models\CartItem;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Regression for the staging pilot: browse_menu on a 41-item, five-category
 * restaurant produced a payload over the kernel's 12,000-character limit, so the
 * model received "The result was too large" while the call was logged as success.
 */
class BrowseMenuPayloadTest extends TestCase
{
    use RefreshDatabase;

    private const CATEGORIES = ['Karahi', 'BBQ', 'Burgers', 'Pizza', 'Drinks'];

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);

        // Replace the fixture's small menu with a staging-sized catalog.
        MenuDeal::where('business_id', $this->fixture->business->id)->delete();
        MenuItem::where('business_id', $this->fixture->business->id)->delete();
    }

    /**
     * Seeds available items spread over the given categories, shaped like a real
     * catalog: descriptions, ingredients, sized items and add-ons. Returns item ids by name.
     *
     * @param  array<int, string>  $categories
     * @return array<string, string>
     */
    private function catalog(Business $business, array $categories, int $items): array
    {
        $ids = [];
        $categoryIds = [];
        foreach ($categories as $name) {
            $categoryIds[] = MenuCategory::create(['business_id' => $business->id, 'name' => $name])->id;
        }
        for ($i = 1; $i <= $items; $i++) {
            $category = $categories[($i - 1) % count($categories)];
            $item = MenuItem::create([
                'business_id' => $business->id,
                'category_id' => $categoryIds[($i - 1) % count($categories)],
                'name' => "{$category} Special {$i}",
                'description' => "House {$category} special number {$i}, slow cooked with fresh tomatoes, green chillies, ginger and our signature spice blend.",
                'ingredients' => 'Chicken, tomatoes, green chillies, ginger, garlic, yoghurt, house spice blend',
                'price' => 400 + $i * 10,
                'is_available' => true,
                'sort_order' => $i,
            ]);
            $ids[$item->name] = (string) $item->id;
            if ($i % 3 === 0) {
                foreach (['Small' => 0, 'Medium' => 300, 'Large' => 600] as $size => $extra) {
                    MenuItemVariant::create(['business_id' => $business->id, 'item_id' => $item->id, 'name' => $size, 'price_override' => $item->price + $extra]);
                }
            }
            foreach (['Extra Cheese' => 80, 'Extra Raita' => 50] as $addOn => $price) {
                MenuItemAddOn::create(['business_id' => $business->id, 'item_id' => $item->id, 'name' => $addOn, 'price' => $price, 'is_available' => true]);
            }
        }

        return $ids;
    }

    private function browse(array $arguments = []): array
    {
        return app(BrowseMenuTool::class)->execute($arguments, new ToolContext($this->fixture->business, $this->fixture->conversation, null))->forModel();
    }

    private function payloadSize(array $payload): int
    {
        return strlen((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    private function limit(): int
    {
        return (int) Config::get('agent.kernel.max_tool_result_chars');
    }

    /** @return array<int, array<string, mixed>> */
    private function listedItems(array $payload): array
    {
        return array_merge(...array_map(fn ($c) => $c['items'] ?? [], $payload['data']['categories'] ?? [[]]));
    }

    public function test_a_41_item_menu_reaches_the_model_through_the_kernel(): void
    {
        $this->catalog($this->fixture->business, self::CATEGORIES, 41);
        MenuDeal::create(['business_id' => $this->fixture->business->id, 'group_name' => 'Family Deals', 'name' => 'Family Feast', 'description' => '2 Karahi, 4 naan, 4 drinks', 'price' => 3200, 'is_available' => true]);

        $llm = new ScriptedLlm([ScriptedLlm::tool('browse_menu', []), ScriptedLlm::text('Here is our menu.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), 'menu dikhao');
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);

        $payload = $llm->lastToolResults(1)[0];
        $this->assertSame('ok', $payload['status'], 'The model receives the menu, not "too large".');
        $this->assertLessThanOrEqual($this->limit(), $this->payloadSize($payload));
        $this->assertSame(self::CATEGORIES, array_column($payload['data']['categories'], 'name'));
        $this->assertCount(41, $this->listedItems($payload));
        $this->assertSame([['deal_id', 'name', 'price', 'includes']], [array_keys($payload['data']['deals'][0])]);
        $this->assertSame(3200.0, (float) $payload['data']['deals'][0]['price']);
        $this->assertSame('success', AiToolCall::sole()->status);
    }

    public function test_the_general_listing_is_compact_and_keeps_ids_sizes_and_prices_exact(): void
    {
        $this->catalog($this->fixture->business, self::CATEGORIES, 41);
        $payload = $this->browse();

        $items = collect($this->listedItems($payload))->keyBy('name');
        foreach (MenuItem::where('business_id', $this->fixture->business->id)->with('variants')->get() as $item) {
            $listed = $items[$item->name];
            $this->assertSame((string) $item->id, $listed['item_id']);
            $this->assertSame((float) $item->price, (float) $listed['price']);
            $this->assertArrayNotHasKey('description', $listed);
            $this->assertArrayNotHasKey('ingredients', $listed);
            $this->assertTrue($listed['has_add_ons'], 'Add-ons are signalled, detail is one category browse away.');
            $expected = $item->variants->map(fn ($v) => ['variant_id' => (string) $v->id, 'name' => $v->name, 'price' => (float) $v->price_override])->values()->all();
            $this->assertSame($expected, array_map(fn ($v) => ['variant_id' => $v['variant_id'], 'name' => $v['name'], 'price' => (float) $v['price']], $listed['sizes_or_variants'] ?? []));
        }
        $this->assertTrue($payload['data']['complete']);
    }

    public function test_category_browsing_returns_full_details_usable_for_ordering(): void
    {
        Config::set('agent.ordering.enabled', true);
        $ids = $this->catalog($this->fixture->business, self::CATEGORIES, 41);

        $payload = $this->browse(['category' => 'Pizza']);

        $this->assertSame('ok', $payload['status']);
        $this->assertSame(['Pizza'], array_column($payload['data']['categories'], 'name'));
        $pizza = collect($payload['data']['categories'][0]['items'])->firstWhere('name', 'Pizza Special 9');
        $this->assertStringContainsString('slow cooked', $pizza['description']);
        $this->assertSame(['Extra Cheese', 'Extra Raita'], array_column($pizza['add_ons'], 'name'));
        $large = collect($pizza['sizes_or_variants'])->firstWhere('name', 'Large');

        // The IDs from the browse result order the exact item, size and add-on at backend prices.
        $context = new ToolContext($this->fixture->business, $this->fixture->conversation, null);
        $result = app(AddToOrderTool::class)->execute(['lines' => [[
            'item_id' => $pizza['item_id'], 'variant_id' => $large['variant_id'], 'quantity' => 1,
            'add_ons' => [['add_on_id' => $pizza['add_ons'][0]['add_on_id']]],
        ]]], $context);
        $this->assertSame('ok', $result->status);
        $line = CartItem::sole();
        $this->assertSame($ids['Pizza Special 9'], (string) $line->menu_item_id);
        $this->assertSame((float) $large['price'] + 80.0, (float) $line->line_total);
    }

    public function test_a_very_large_catalog_degrades_to_a_bounded_truthful_summary(): void
    {
        $categories = ['Karahi', 'BBQ', 'Burgers', 'Pizza', 'Drinks', 'Rice', 'Desserts', 'Sides'];
        $this->catalog($this->fixture->business, $categories, 400);

        $payload = $this->browse();

        $this->assertSame('ok', $payload['status'], 'Never "too large", never "empty".');
        $this->assertLessThanOrEqual($this->limit(), $this->payloadSize($payload));
        $this->assertFalse($payload['data']['complete']);
        $this->assertStringContainsString('browse_menu with a category', $payload['data']['note']);
        $this->assertSame($categories, array_column($payload['data']['categories'], 'name'));
        foreach ($payload['data']['categories'] as $category) {
            $this->assertSame(50, $category['item_count'], 'Every category reports its true size.');
        }
        // Anything listed is real: names and prices match the catalog exactly.
        $catalog = MenuItem::where('business_id', $this->fixture->business->id)->pluck('price', 'name');
        foreach ($this->listedItems($payload) as $item) {
            $this->assertSame((float) $catalog[$item['name']], (float) $item['price']);
        }

        // Category browsing still reaches the details within the limit.
        $karahi = $this->browse(['category' => 'Karahi']);
        $this->assertSame('ok', $karahi['status']);
        $this->assertLessThanOrEqual($this->limit(), $this->payloadSize($karahi));
        $this->assertSame(50, $karahi['data']['categories'][0]['item_count']);
    }

    public function test_the_recorded_status_matches_what_the_model_received(): void
    {
        $this->catalog($this->fixture->business, self::CATEGORIES, 41);
        Config::set('agent.kernel.max_tool_result_chars', 150);

        $llm = new ScriptedLlm([ScriptedLlm::tool('browse_menu', []), ScriptedLlm::text('Sorry.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), 'menu');
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);

        $this->assertSame('rejected', $llm->lastToolResults(1)[0]['status']);
        $call = AiToolCall::sole();
        $this->assertSame('failed', $call->status, 'A payload the model never received is not a success.');
        $this->assertSame('rejected', $call->output['status']);
    }

    public function test_an_empty_catalog_is_still_reported_as_not_configured(): void
    {
        $payload = $this->browse();

        $this->assertSame('not_configured', $payload['status']);
    }

    public function test_another_tenants_catalog_never_appears(): void
    {
        $this->catalog($this->fixture->business, self::CATEGORIES, 41);
        $other = Business::create(['name' => 'Other Grill', 'slug' => 'other-grill-'.Str::random(6), 'type' => 'restaurant', 'is_active' => true]);
        $this->catalog($other, ['Secret Menu'], 5);

        $all = json_encode($this->browse());
        $this->assertStringNotContainsString('Secret Menu', $all);
        $this->assertCount(41, $this->listedItems($this->browse()));
        $this->assertSame('not_configured', $this->browse(['category' => 'Secret Menu'])['status']);
    }
}
