<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\CustomerNotices;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\Agent\Restaurant\MenuDeliveryService;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Business;
use App\Models\Cart;
use App\Models\MenuCategory;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Synthetic test conversations through the real kernel path (kernel and ordering
 * enabled): complete-menu delivery is a flyer XOR a text menu with no extra AI
 * text, reset clears only the current draft, and pickup COD reads "Cash on Pickup".
 */
class KernelMenuResetAndPickupTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    private function script(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function inbound(string $text): Message
    {
        return app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
    }

    private function process(Message $inbound): void
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);
    }

    /** @return array<int, Message> Outbound messages answering this inbound message */
    private function answers(Message $inbound): array
    {
        return Message::where('conversation_id', $this->fixture->conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->orderBy('created_at')->get()->all();
    }

    private function flyer(?Business $business = null, string $name = 'menu.jpg', bool $stored = true): MenuFlyer
    {
        $business ??= $this->fixture->business;
        $path = 'menu-flyers/'.$business->id.'/'.Str::random(8).'-'.$name;
        if ($stored) {
            Storage::disk('public')->put($path, 'flyer-bytes');
        }

        return MenuFlyer::create([
            'business_id' => $business->id, 'storage_disk' => 'public', 'original_name' => $name, 'file_path' => $path,
            'file_url' => '', 'file_size' => 11, 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'status' => 'ready',
        ]);
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    private function menuTurn(string $text = 'menu bhej dein'): Message
    {
        $this->script([ScriptedLlm::tool('send_menu', []), ScriptedLlm::text('Yeh raha hamara menu! Aur kuch chahiye?')]);
        $inbound = $this->inbound($text);
        $this->process($inbound);

        return $inbound;
    }

    public function test_a_usable_flyer_is_sent_as_the_only_answer(): void
    {
        $flyer = $this->flyer();

        [$only, $extra] = $this->answers($this->menuTurn()) + [null, null];

        $this->assertNull($extra, 'No separate text menu and no AI follow-up.');
        $this->assertSame('image', $only->message_type);
        $this->assertSame('[Menu flyer image]', $only->content);
        $this->assertSame((string) $flyer->id, $only->metadata['flyer_id']);
        $this->assertTrue($only->metadata['is_menu_delivery']);
        $this->assertStringNotContainsString('http', $only->content);
    }

    public function test_without_a_flyer_a_structured_text_menu_from_the_catalog_is_the_only_answer(): void
    {
        $answers = $this->answers($this->menuTurn());

        $this->assertCount(1, $answers);
        $menu = $answers[0];
        $this->assertNotContains($menu->message_type, ['image', 'document'], 'Text only, no media.');
        $this->assertSame('text', $menu->metadata['menu_format']);
        foreach (['*Burgers*', '• Zinger Burger — Rs 550', '• Chicken Tikka Pizza — Small Rs 900 · Medium Rs 1,400 · Large Rs 1,900', '• Fries — Regular Rs 250 · Large Rs 350', '*Deals*', 'Family Feast — Rs 3,200'] as $line) {
            $this->assertStringContainsString($line, $menu->content);
        }
        $this->assertStringNotContainsString('Mutton Karahi', $menu->content, 'Unavailable items are not listed.');
        $this->assertStringNotContainsString('Aur kuch chahiye', $menu->content);
    }

    public function test_an_unusable_flyer_falls_back_to_the_text_menu(): void
    {
        $missing = $this->flyer(stored: false);

        $answers = $this->answers($this->menuTurn());

        $this->assertCount(1, $answers);
        $this->assertSame('text', $answers[0]->metadata['menu_format']);
        $this->assertSame('missing', $missing->fresh()->status);
    }

    public function test_several_flyers_send_one_newest_flyer_and_never_another_tenants(): void
    {
        $older = $this->flyer(name: 'old.jpg');
        $older->forceFill(['created_at' => now()->subDay()])->save();
        $newest = $this->flyer(name: 'new.jpg');
        $other = Business::create(['name' => 'Other', 'slug' => 'other-'.Str::random(6), 'type' => 'restaurant', 'is_active' => true]);
        $foreign = $this->flyer($other, 'foreign.jpg');
        $foreign->forceFill(['created_at' => now()->addDay()])->save();

        $answers = $this->answers($this->menuTurn());

        $this->assertCount(1, $answers);
        $this->assertSame((string) $newest->id, $answers[0]->metadata['flyer_id']);
    }

    public function test_a_specific_dish_question_is_answered_normally_without_the_menu(): void
    {
        $this->flyer();
        $this->script([ScriptedLlm::tool('search_menu', ['query' => 'chicken tikka pizza']), ScriptedLlm::text('Chicken Tikka Pizza: Small Rs 900, Medium Rs 1,400, Large Rs 1,900.')]);
        $inbound = $this->inbound('Chicken Tikka Pizza kitne ka hai?');
        $this->process($inbound);

        $answers = $this->answers($inbound);
        $this->assertCount(1, $answers);
        $this->assertNull($answers[0]->metadata['is_menu_delivery'] ?? null);
        $this->assertStringContainsString('Rs 1,400', $answers[0]->content);
    }

    public function test_menu_together_with_an_order_keeps_the_order_reply(): void
    {
        $this->flyer();
        $this->script([
            ScriptedLlm::tools([['send_menu', []], ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 2]]]]]),
            ScriptedLlm::text('2 Coke add kar di hain.'),
        ]);
        $inbound = $this->inbound('menu bhejo aur 2 coke add kar do');
        $this->process($inbound);

        $answers = $this->answers($inbound);
        $this->assertSame(['image', null], array_map(fn ($m) => $m->message_type === 'image' ? 'image' : null, $answers), 'Menu first, then the order reply.');
        $this->assertSame('2 Coke add kar di hain.', $answers[1]->content);
        $this->assertSame(2, (int) Cart::where('conversation_id', $this->fixture->conversation->id)->where('status', 'active')->first()->items()->sum('quantity'));
    }

    public function test_a_redelivered_menu_request_sends_no_second_flyer(): void
    {
        $this->flyer();
        $inbound = $this->menuTurn();

        $this->process($inbound);
        $this->process($inbound);

        $this->assertCount(1, $this->answers($inbound));
        $this->assertSame(1, Message::where('conversation_id', $this->fixture->conversation->id)->where('message_type', 'image')->count());
    }

    public function test_a_menu_of_a_few_hundred_items_is_sent_in_several_messages_and_never_cut_mid_category_line(): void
    {
        $category = MenuCategory::create(['business_id' => $this->fixture->business->id, 'name' => 'Specials']);
        for ($i = 1; $i <= 150; $i++) {
            MenuItem::create(['business_id' => $this->fixture->business->id, 'category_id' => $category->id, 'name' => "Chef Special Platter Number {$i}", 'price' => 1000 + $i, 'is_available' => true]);
        }

        $messages = app(MenuDeliveryService::class)->textMenuMessages($this->fixture->business);

        $this->assertGreaterThan(1, count($messages));
        foreach ($messages as $message) {
            $this->assertLessThanOrEqual(MenuDeliveryService::MAX_TEXT_CHARS, mb_strlen($message));
        }
        $all = implode("\n", $messages);
        for ($i = 1; $i <= 150; $i++) {
            $this->assertStringContainsString('• Chef Special Platter Number '.$i.' — Rs '.number_format(1000 + $i), $all);
        }
        $this->assertStringContainsString('*Specials* (contd.)', $all, 'A long category continues in the next message with its heading.');
    }

    public function test_a_menu_too_large_even_for_the_message_limit_becomes_a_truthful_category_summary(): void
    {
        $category = MenuCategory::create(['business_id' => $this->fixture->business->id, 'name' => 'Specials']);
        $rows = [];
        for ($i = 1; $i <= 900; $i++) {
            $rows[] = ['id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $this->fixture->business->id, 'category_id' => $category->id, 'name' => "Chef Special Platter Number {$i}", 'price' => 1000 + $i, 'is_available' => true, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            MenuItem::insert($chunk);
        }

        $messages = app(MenuDeliveryService::class)->textMenuMessages($this->fixture->business);
        $text = $messages[0];

        $this->assertCount(1, $messages);
        $this->assertLessThanOrEqual(MenuDeliveryService::MAX_TEXT_CHARS, mb_strlen($text));
        $this->assertStringContainsString('• Specials (900 items)', $text);
        $this->assertStringContainsString('• Burgers (2 items)', $text);
        $this->assertStringNotContainsString('Rs', $text, 'No partial price list.');
    }

    public function test_the_menu_request_reaches_the_customer_as_ordered_messages(): void
    {
        $category = MenuCategory::create(['business_id' => $this->fixture->business->id, 'name' => 'Specials']);
        for ($i = 1; $i <= 150; $i++) {
            MenuItem::create(['business_id' => $this->fixture->business->id, 'category_id' => $category->id, 'name' => "Chef Special Platter Number {$i}", 'price' => 1000 + $i, 'is_available' => true]);
        }
        $this->script([ScriptedLlm::tool('send_menu', []), ScriptedLlm::text('unused')]);
        $inbound = $this->inbound('show me the menu');

        $this->process($inbound);

        $parts = $this->answers($inbound);
        $this->assertGreaterThan(1, count($parts));
        $numbers = array_map(fn ($m) => $m->metadata['menu_part'], $parts);
        sort($numbers);
        $this->assertSame(range(1, count($parts)), $numbers);
        $this->assertSame(count($parts), $parts[0]->metadata['menu_parts']);
    }

    public function test_reset_before_checkout_clears_the_draft_without_a_model_call(): void
    {
        $this->script([ScriptedLlm::tool('add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 2]]]), ScriptedLlm::text('Added.')]);
        $this->process($this->inbound('2 zinger'));
        $transaction = AgentTransaction::sole();

        $llm = $this->script([ScriptedLlm::text('should not be used')]);
        $reset = $this->inbound('clear');
        $this->process($reset);

        $this->assertSame([], $llm->requests, 'Reset is deterministic.');
        $this->assertSame(CustomerNotices::text('reset', 'english'), $this->answers($reset)[0]->content);
        $this->assertSame(AgentTransaction::STATE_CANCELLED, $transaction->fresh()->state);
        $this->assertNull($transaction->fresh()->active_key);
        $this->assertSame('abandoned', Cart::findOrFail($transaction->cart_id)->status);
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $this->fixture->conversation->fresh()->metadata['agent_architecture'], 'Kernel ownership is kept.');
        $this->assertTrue(AgentKernelRouting::handles($this->fixture->conversation->fresh()));
    }

    public function test_reset_after_a_summary_invalidates_it_for_good(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->inbound('1 zinger pickup cash'));
        $request = AgentConfirmationRequest::sole();
        $this->assertSame(AgentConfirmationRequest::STATUS_ISSUED, $request->status);

        $this->travel(2)->seconds();
        $this->process($this->inbound('new order'));
        $this->assertSame(AgentConfirmationRequest::STATUS_SUPERSEDED, $request->fresh()->status);
        $this->assertNull($request->fresh()->active_key);

        // The old summary can no longer be confirmed, whatever the model attempts.
        $this->travel(2)->seconds();
        $llm = $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Not placed.')]);
        $this->process($this->inbound('yes'));
        $this->assertSame('CONFIRMATION_NOT_ACTIVE', $llm->lastToolResults(1)[0]['data']['code']);
        $this->assertSame(0, RestaurantOrder::count());
    }

    public function test_reset_after_an_order_keeps_the_placed_order(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->inbound('1 coke pickup cash'));
        $request = AgentConfirmationRequest::sole();
        $this->travel(2)->seconds();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Placed.')]);
        $this->process($this->inbound('yes'));
        $order = RestaurantOrder::sole();

        $this->travel(2)->seconds();
        $this->process($this->inbound('/reset'));

        $this->assertSame($order->status, $order->fresh()->status);
        $this->assertSame((float) $order->total, (float) $order->fresh()->total);
        $this->assertSame(AgentTransaction::STATE_COMMITTED, AgentTransaction::where('committed_order_id', $order->id)->sole()->state);
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_pickup_cod_reads_cash_on_pickup_while_the_code_stays_cod(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->inbound('1 coke pickup cash'));
        $request = AgentConfirmationRequest::sole();

        $this->assertStringContainsString('Payment: Cash on Pickup', $request->summary_text);
        $this->assertStringNotContainsString('Cash on Delivery', $request->summary_text);
        $this->assertSame('cod', $request->summary['payment_method']);
        $this->assertSame('cod', AgentTransaction::sole()->payment_method);

        $this->travel(2)->seconds();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Placed.')]);
        $this->process($this->inbound('yes'));
        $this->assertSame('cod', RestaurantOrder::sole()->payment_method, 'The committed order keeps the canonical code.');
    }

    public function test_delivery_cod_still_reads_cash_on_delivery(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'delivery', 'delivery_address' => 'House 12, Street 4, Gulshan-e-Iqbal, Karachi', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->inbound('1 coke delivery gulshan cash'));

        $summary = AgentConfirmationRequest::sole()->summary_text;
        $this->assertStringContainsString('Payment: Cash on Delivery (COD)', $summary);
        $this->assertStringNotContainsString('Cash on Pickup', $summary);
    }
}
