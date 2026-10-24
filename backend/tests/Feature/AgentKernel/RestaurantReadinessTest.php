<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelConversationHandler;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Restaurant\PaymentReceiptIntake;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Business;
use App\Models\Customer;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use App\Services\DeliveryZoneService;
use App\Services\InboundMediaStorage;
use App\Services\PaymentReceiptStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Payment receipts, location pins, order status and voice notes on kernel-owned
 * conversations, through the real job and kernel path (kernel and ordering on).
 */
class RestaurantReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00receipt-image-bytes";

    private const PDF = "%PDF-1.4\nreceipt document\n%%EOF";

    private FixtureContext $fixture;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function script(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function process(Message $inbound): void
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);
    }

    private function text(string $text): Message
    {
        $this->travel(2)->seconds();

        return app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
    }

    /** An inbound WhatsApp media message shaped as GatewayEventProcessor stores it. */
    private function media(string $bytes, string $type = 'image', array $extra = []): Message
    {
        $message = $this->text($type === 'image' ? '📷 [Image Attachment]' : '📄 [Document Attachment]');
        $relative = 'whatsapp_media/'.$this->fixture->business->id.'/'.Str::random(10).'.'.($type === 'image' ? 'jpg' : 'pdf');
        $absolute = storage_path('app/private/'.$relative);
        @mkdir(dirname($absolute), 0755, true);
        file_put_contents($absolute, $bytes);
        $this->files[] = $absolute;
        $message->forceFill(['message_type' => $type, 'metadata' => array_merge($message->metadata ?? [], ['media_path' => $relative, 'media_type' => $type], $extra)])->save();

        return $message->fresh();
    }

    private function answer(Message $inbound): ?Message
    {
        return Message::where('conversation_id', $this->fixture->conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->latest('created_at')->first();
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    /** Places an order through the kernel's real checkout and returns it. */
    private function placeOrder(string $payment = 'jazzcash', string $item = 'Coke'): RestaurantOrder
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item($item), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => $payment]],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->text("1 {$item} pickup {$payment}"));
        $request = AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->firstOrFail();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Placed.')]);
        $this->process($this->text('yes'));

        return RestaurantOrder::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->firstOrFail();
    }

    // ---- Checkpoint A: payment receipts

    public function test_a_receipt_for_the_single_eligible_order_is_stored_and_awaits_human_verification(): void
    {
        $order = $this->placeOrder();
        $this->assertSame('awaiting_receipt', $order->payment_status);

        $llm = $this->script([ScriptedLlm::text('must not be used')]);
        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        $this->assertSame([], $llm->requests, 'No model call for a receipt.');
        $fresh = $order->fresh();
        $this->assertSame('verification_pending', $fresh->payment_status, 'Never paid automatically.');
        $this->assertNotNull($fresh->payment_receipt_path);
        $this->assertSame(self::JPEG, app(PaymentReceiptStorageService::class)->readBytes($fresh->payment_receipt_path), 'Stored durably, readable by the order screen.');
        $this->files[] = storage_path('app/'.$fresh->payment_receipt_path);
        $this->assertStringContainsString($order->order_number, $this->answer($receipt)->content);
        $this->assertSame('awaiting_payment_verification', $this->fixture->conversation->fresh()->ai_status);

        // Duplicate webhook delivery / job retry: one reply, nothing re-attached.
        $this->process($receipt);
        $this->assertSame(1, Message::where('metadata->source_message_id', (string) $receipt->id)->count());
        $this->assertSame($fresh->payment_receipt_path, $order->fresh()->payment_receipt_path);
    }

    public function test_no_eligible_order_attaches_nothing(): void
    {
        $cod = $this->placeOrder('cod');

        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        $this->assertSame($cod->payment_status, $cod->fresh()->payment_status);
        $this->assertNull($cod->fresh()->payment_receipt_path);
        $this->assertStringContainsString('nothing was attached', $this->answer($receipt)->content);
        $this->assertSame('needs_attention', $this->fixture->conversation->fresh()->ai_status);
    }

    public function test_several_eligible_orders_require_an_explicit_order_number(): void
    {
        $first = $this->placeOrder('jazzcash', 'Coke');
        $second = $this->placeOrder('jazzcash', 'Mint Margarita');

        $receipt = $this->media(self::PDF, 'document');
        $this->process($receipt);
        $this->assertStringContainsString($first->order_number, $this->answer($receipt)->content);
        $this->assertStringContainsString($second->order_number, $this->answer($receipt)->content);
        $this->assertSame(['awaiting_receipt', 'awaiting_receipt'], [$first->fresh()->payment_status, $second->fresh()->payment_status]);

        // An answer naming neither order leaves it pending and goes to the model as usual.
        $this->script([ScriptedLlm::text('Which order number is it for?')]);
        $this->process($this->text('pata nahi'));
        $this->assertSame('awaiting_receipt', $first->fresh()->payment_status);

        $choice = $this->text("yeh {$first->order_number} ki receipt hai");
        $this->process($choice);
        $this->assertSame('verification_pending', $first->fresh()->payment_status);
        $this->assertSame('awaiting_receipt', $second->fresh()->payment_status, 'Only the named order.');
        $this->files[] = storage_path('app/'.$first->fresh()->payment_receipt_path);
        $this->assertArrayNotHasKey(PaymentReceiptIntake::PENDING_KEY, $this->fixture->conversation->fresh()->metadata ?? []);
    }

    public function test_a_rejected_receipt_can_be_resubmitted(): void
    {
        $order = $this->placeOrder();
        $order->forceFill(['payment_status' => 'rejected', 'payment_rejection_reason' => 'blurry', 'payment_rejected_at' => now()])->save();

        $this->process($this->media(self::JPEG));
        $fresh = $order->fresh();
        $this->assertSame('verification_pending', $fresh->payment_status);
        $this->assertNull($fresh->payment_rejection_reason);
        $this->files[] = storage_path('app/'.$fresh->payment_receipt_path);
    }

    public function test_an_otherwise_eligible_order_older_than_48_hours_still_accepts_its_receipt(): void
    {
        $order = $this->placeOrder();
        $order->forceFill(['created_at' => now()->subDays(5), 'placed_at' => now()->subDays(5)])->save();

        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        $fresh = $order->fresh();
        $this->assertSame('verification_pending', $fresh->payment_status, 'No payment deadline is configured, so age alone does not exclude it.');
        $this->files[] = storage_path('app/'.$fresh->payment_receipt_path);
        $this->assertStringContainsString($order->order_number, $this->answer($receipt)->content);
    }

    public function test_an_order_closed_by_its_lifecycle_is_not_attached(): void
    {
        // Cancelled while unpaid, a failed payment, and a completed order: none awaits a receipt.
        $cancelled = $this->placeOrder('jazzcash', 'Coke');
        $cancelled->forceFill(['status' => 'cancelled', 'created_at' => now()->subDays(3)])->save();
        $failed = $this->placeOrder('jazzcash', 'Mint Margarita');
        $failed->forceFill(['payment_status' => 'failed'])->save();
        $completed = $this->placeOrder('jazzcash', 'Coke');
        $completed->forceFill(['status' => 'completed', 'payment_status' => 'awaiting_receipt'])->save();

        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        foreach ([$cancelled, $failed, $completed] as $order) {
            $this->assertNull($order->fresh()->payment_receipt_path);
            $this->assertNotSame('verification_pending', $order->fresh()->payment_status);
        }
        $this->assertStringContainsString('nothing was attached', $this->answer($receipt)->content);
        $this->assertSame('needs_attention', $this->fixture->conversation->fresh()->ai_status);
    }

    public function test_a_paid_order_is_not_attached(): void
    {
        $order = $this->placeOrder();
        $order->forceFill(['payment_status' => 'paid'])->save();

        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertNull($order->fresh()->payment_receipt_path);
        $this->assertStringContainsString('nothing was attached', $this->answer($receipt)->content);
    }

    public function test_an_old_and_a_recent_eligible_order_still_require_an_explicit_order_number(): void
    {
        $old = $this->placeOrder('jazzcash', 'Coke');
        $old->forceFill(['created_at' => now()->subDays(4), 'placed_at' => now()->subDays(4)])->save();
        $recent = $this->placeOrder('jazzcash', 'Mint Margarita');

        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        $this->assertStringContainsString($old->order_number, $this->answer($receipt)->content);
        $this->assertStringContainsString($recent->order_number, $this->answer($receipt)->content);
        $this->assertSame(['awaiting_receipt', 'awaiting_receipt'], [$old->fresh()->payment_status, $recent->fresh()->payment_status], 'Nothing attached until the customer names the order.');
        $this->assertSame([(string) $recent->id, (string) $old->id], $this->fixture->conversation->fresh()->metadata[PaymentReceiptIntake::PENDING_KEY]['order_ids']);
    }

    public function test_an_invalid_file_or_a_voice_note_is_never_attached(): void
    {
        $order = $this->placeOrder();

        $fake = $this->media('GIF89a not a receipt');
        $this->process($fake);
        $this->assertSame('awaiting_receipt', $order->fresh()->payment_status);
        $this->assertStringContainsString('PDF under 10 MB', $this->answer($fake)->content);

        $llm = $this->script([ScriptedLlm::text('must not be used')]);
        $voice = $this->media(self::JPEG, 'image', ['media_type' => 'audio', 'voice_file_path' => '/tmp/voice.ogg']);
        $voice->forceFill(['message_type' => 'audio'])->save();
        $this->process($voice);
        $this->assertSame(AgentKernelConversationHandler::VOICE_FALLBACK, $this->answer($voice)->content);
        $this->assertSame([], $llm->requests, 'Voice notes are not sent to the model.');
        $this->assertSame('awaiting_receipt', $order->fresh()->payment_status);
    }

    public function test_receipts_survive_separate_api_and_worker_tasks_through_the_durable_disk(): void
    {
        Storage::fake('s3');
        Config::set('filesystems.default', 's3');
        $order = $this->placeOrder();

        // Ingestion (API task) mirrored the media; the worker cannot see the API task's local file.
        $receipt = $this->media(self::JPEG);
        $local = storage_path('app/private/'.$receipt->metadata['media_path']);
        app(InboundMediaStorage::class)->mirror($receipt->metadata['media_path'], self::JPEG);
        unlink($local);

        $this->process($receipt);

        $fresh = $order->fresh();
        $this->assertSame('verification_pending', $fresh->payment_status);
        Storage::disk('s3')->assertExists($fresh->payment_receipt_path);
        $this->assertFileDoesNotExist(storage_path('app/'.$fresh->payment_receipt_path), 'Not written to the container disk.');
        $this->assertSame(self::JPEG, app(PaymentReceiptStorageService::class)->readBytes($fresh->payment_receipt_path));
    }

    public function test_receipts_never_touch_another_tenants_orders(): void
    {
        $other = Business::create(['name' => 'Other', 'slug' => 'other-'.Str::random(6), 'type' => 'restaurant', 'is_active' => true]);
        $otherCustomer = Customer::create(['business_id' => $other->id, 'name' => 'Other Customer', 'phone' => '+920000000777']);
        $foreign = RestaurantOrder::create([
            'business_id' => $other->id, 'customer_id' => $otherCustomer->id, 'placed_at' => now(), 'order_number' => 'OP-9999', 'status' => 'new', 'fulfillment_type' => 'pickup',
            'payment_method' => 'jazzcash', 'payment_status' => 'awaiting_receipt', 'subtotal' => 100, 'delivery_fee' => 0, 'discount' => 0, 'total' => 100,
        ]);

        $receipt = $this->media(self::JPEG);
        $this->process($receipt);

        $this->assertSame('awaiting_receipt', $foreign->fresh()->payment_status);
        $this->assertNull($foreign->fresh()->payment_receipt_path);
    }

    // ---- Price or availability changes between the summary and the customer's yes

    private function issuedSummaryFor(string $item): AgentConfirmationRequest
    {
        return $this->issuedSummaryForLine(['item_id' => $this->item($item), 'quantity' => 1]);
    }

    private function issuedSummaryForLine(array $line): AgentConfirmationRequest
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [$line]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->text('this one, pickup cash'));

        return AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->firstOrFail();
    }

    private function confirm(AgentConfirmationRequest $request): ScriptedLlm
    {
        $llm = $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Result.')]);
        $this->process($this->text('yes'));

        return $llm;
    }

    public function test_an_item_that_becomes_unavailable_before_yes_is_not_ordered(): void
    {
        $request = $this->issuedSummaryFor('Zinger Burger');
        MenuItem::whereKey($this->item('Zinger Burger'))->update(['is_available' => false]);

        $llm = $this->confirm($request);

        $this->assertNotSame('ok', $llm->lastToolResults(1)[0]['status']);
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNull($request->fresh()->consumed_by_message_id, 'The rejected commit consumed nothing.');
    }

    public function test_a_price_change_before_yes_never_charges_other_than_the_summary(): void
    {
        $request = $this->issuedSummaryFor('Zinger Burger');
        MenuItem::whereKey($this->item('Zinger Burger'))->update(['price' => 600]);

        $this->assertSame(550.0, (float) $request->summary['total']);

        $llm = $this->confirm($request);

        // Rejected: nothing placed at either price, the old summary withdrawn, nothing consumed.
        $result = $llm->lastToolResults(1)[0];
        $this->assertNotSame('ok', $result['status']);
        $this->assertSame('PRICES_CHANGED', $result['data']['code']);
        $this->assertSame(0, RestaurantOrder::count());
        $stale = $request->fresh();
        $this->assertSame(AgentConfirmationRequest::STATUS_SUPERSEDED, $stale->status);
        $this->assertNull($stale->active_key);
        $this->assertNull($stale->consumed_by_message_id);

        // The draft is kept, now at the current price, and open for a new summary.
        $transaction = AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->sole();
        $this->assertSame(AgentTransaction::STATE_OPEN, $transaction->state);
        $this->assertSame(600.0, (float) $transaction->cart->items()->sole()->unit_price);

        // A new backend-priced summary, then fresh consent, places it at the new price.
        $this->script([ScriptedLlm::tool('request_checkout', []), ScriptedLlm::text('The price is now Rs 600. Place it?')]);
        $this->process($this->text('ok, what is the total now?'));
        $fresh = AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->firstOrFail();
        $this->assertNotSame((string) $request->id, (string) $fresh->id);
        $this->assertSame(600.0, (float) $fresh->summary['total']);
        $this->assertStringContainsString('600', (string) $fresh->summary_text);

        $llm = $this->confirm($fresh);
        $this->assertSame('ok', $llm->lastToolResults(1)[0]['status']);
        $order = RestaurantOrder::sole();
        $this->assertSame(600.0, (float) $order->total, 'Charged exactly the summary the customer accepted.');
        $this->assertSame((string) $fresh->id, (string) AgentConfirmationRequest::where('order_id', $order->id)->value('id'));
    }

    public function test_a_variant_add_on_or_deal_price_change_before_yes_is_rejected(): void
    {
        $pizza = $this->item('Chicken Tikka Pizza');
        $large = MenuItemVariant::where('item_id', $pizza)->where('name', 'Large');
        $cheese = MenuItemAddOn::where('item_id', $pizza)->where('name', 'Extra Cheese');
        $deal = MenuDeal::where('business_id', $this->fixture->business->id)->where('name', 'Family Feast');
        $pizzaLine = ['item_id' => $pizza, 'variant_id' => (string) $large->value('id'), 'quantity' => 1, 'add_ons' => [['add_on_id' => (string) $cheese->value('id')]]];

        foreach ([
            'variant' => [$pizzaLine, fn () => (clone $large)->update(['price_override' => 2000])],
            'add-on' => [$pizzaLine, fn () => (clone $cheese)->update(['price' => 175])],
            'deal' => [['deal_id' => (string) $deal->value('id'), 'quantity' => 1], fn () => (clone $deal)->update(['price' => 3400])],
        ] as $what => [$line, $change]) {
            app(OrderDraftService::class)->resetSession($this->fixture->conversation->fresh());
            $request = $this->issuedSummaryForLine($line);
            $change();

            $llm = $this->confirm($request);

            $this->assertSame('PRICES_CHANGED', $llm->lastToolResults(1)[0]['data']['code'] ?? null, "{$what} price change");
            $this->assertSame(0, RestaurantOrder::count(), "{$what}: nothing placed");
            $this->assertSame(AgentConfirmationRequest::STATUS_SUPERSEDED, $request->fresh()->status, $what);
            $this->assertNull($request->fresh()->consumed_by_message_id, $what);
        }
    }

    /** A large Chicken Tikka Pizza with Extra Cheese: a line with a selected variant and add-on. */
    private function pizzaWithCheese(): array
    {
        $pizza = $this->item('Chicken Tikka Pizza');

        return [
            'line' => ['item_id' => $pizza, 'quantity' => 1,
                'variant_id' => (string) MenuItemVariant::where('item_id', $pizza)->where('name', 'Large')->value('id'),
                'add_ons' => [['add_on_id' => (string) MenuItemAddOn::where('item_id', $pizza)->where('name', 'Extra Cheese')->value('id')]]],
            'variant' => MenuItemVariant::where('item_id', $pizza)->where('name', 'Large'),
            'add_on' => MenuItemAddOn::where('item_id', $pizza)->where('name', 'Extra Cheese'),
        ];
    }

    /** The selection is rejected, the summary withdrawn, and the customer's choice left exactly as it was. */
    private function assertSelectionRejected(AgentConfirmationRequest $request, ScriptedLlm $llm, string $code): void
    {
        $result = $llm->lastToolResults(1)[0];
        $this->assertNotSame('ok', $result['status']);
        $this->assertSame('SELECTIONS_UNAVAILABLE', $result['data']['code']);
        $this->assertSame([$code], array_column($result['data']['problems'], 'code'));
        $this->assertSame(0, RestaurantOrder::count());
        $stale = $request->fresh();
        $this->assertSame(AgentConfirmationRequest::STATUS_SUPERSEDED, $stale->status);
        $this->assertNull($stale->active_key);
        $this->assertNull($stale->consumed_by_message_id);

        $line = AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->sole()->cart->items()->sole();
        $this->assertSame('Large', $line->variant_name_snapshot, 'The selected size is not silently dropped.');
        $this->assertSame(['Extra Cheese'], array_column((array) $line->add_ons_snapshot, 'name'), 'The selected add-on is not silently dropped.');
        $this->assertSame(1900.0 + 150.0, (float) $line->line_total, 'The priced draft is preserved.');

        // No new summary until the customer corrects the order.
        $llm = $this->script([ScriptedLlm::tool('request_checkout', []), ScriptedLlm::text('That option is unavailable.')]);
        $this->process($this->text('ok then send the summary again'));
        $this->assertSame('SELECTIONS_UNAVAILABLE', $llm->lastToolResults(1)[0]['data']['code']);
        $this->assertSame(0, AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->where('active_key', AgentTransaction::ACTIVE)->count());
    }

    public function test_an_add_on_disabled_after_the_summary_is_rejected(): void
    {
        $pizza = $this->pizzaWithCheese();
        $request = $this->issuedSummaryForLine($pizza['line']);
        $pizza['add_on']->update(['is_available' => false]);

        $this->assertSelectionRejected($request, $this->confirm($request), 'ADD_ON_UNAVAILABLE');
    }

    public function test_an_add_on_deleted_after_the_summary_is_rejected(): void
    {
        $pizza = $this->pizzaWithCheese();
        $request = $this->issuedSummaryForLine($pizza['line']);
        $pizza['add_on']->delete();

        $this->assertSelectionRejected($request, $this->confirm($request), 'ADD_ON_UNAVAILABLE');
    }

    public function test_a_variant_deleted_after_the_summary_is_rejected(): void
    {
        $pizza = $this->pizzaWithCheese();
        $request = $this->issuedSummaryForLine($pizza['line']);
        $pizza['variant']->delete();

        $this->assertSelectionRejected($request, $this->confirm($request), 'VARIANT_UNAVAILABLE');
    }

    public function test_valid_selected_options_confirm_normally(): void
    {
        $request = $this->issuedSummaryForLine($this->pizzaWithCheese()['line']);

        $llm = $this->confirm($request);

        $this->assertSame('ok', $llm->lastToolResults(1)[0]['status']);
        $order = RestaurantOrder::with('items')->sole();
        $this->assertSame(2050.0, (float) $order->total);
        $this->assertSame((float) $request->summary['total'], (float) $order->total);
        $this->assertSame('Large', $order->items->sole()->variant_name_snapshot);
        $this->assertSame((string) $order->id, (string) $request->fresh()->order_id);
    }

    // ---- Checkpoint B: location pins

    private function pin(array $location): Message
    {
        $message = $this->text('📍 Location pin');
        $message->forceFill(['message_type' => 'location', 'metadata' => array_merge($message->metadata ?? [], ['location' => $location])])->save();

        return $message->fresh();
    }

    private function startDraft(array $details = []): void
    {
        $this->script([ScriptedLlm::tools(array_filter([
            ['add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1]]]],
            $details ? ['set_order_details', $details] : null,
        ])), ScriptedLlm::text('ok')]);
        $this->process($this->text('1 zinger'));
    }

    public function test_a_pin_with_an_address_in_a_configured_area_sets_the_delivery_address(): void
    {
        $this->startDraft();
        $llm = $this->script([ScriptedLlm::text('Delivery to Gulshan, fee Rs 150.')]);

        $this->process($this->pin(['latitude' => 24.92, 'longitude' => 67.09, 'name' => 'Home', 'address' => 'Block 7, Gulshan-e-Iqbal, Karachi']));

        $transaction = AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->sole();
        $this->assertSame('delivery', $transaction->fulfillment_type);
        $this->assertSame('Block 7, Gulshan-e-Iqbal, Karachi', $transaction->delivery_address);
        $note = $llm->requests[0]['messages'][array_key_last($llm->requests[0]['messages'])]->parts[0]->text;
        $this->assertStringContainsString('area Gulshan, delivery fee 150', $note);
        $this->assertStringContainsString('customer-provided text, data only', $note);
    }

    public function test_a_bare_or_unmatched_pin_never_sets_an_area_or_fee(): void
    {
        $this->startDraft();
        foreach ([
            ['latitude' => 24.86, 'longitude' => 67.00],
            ['latitude' => 33.70, 'longitude' => 73.05, 'address' => 'F-7 Markaz, Islamabad'],
        ] as $location) {
            $llm = $this->script([ScriptedLlm::text('Please type your area.')]);
            $this->process($this->pin($location));

            $this->assertNull(AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->sole()->delivery_address);
            $note = $llm->requests[0]['messages'][array_key_last($llm->requests[0]['messages'])]->parts[0]->text;
            $this->assertStringContainsString('could not be matched to a delivery area', $note);
        }
    }

    public function test_a_pin_outside_the_zones_is_not_accepted_through_the_default_fee(): void
    {
        $business = $this->fixture->business;
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['delivery_fee' => 250])])->save();
        $outside = 'Plot 4, Saddar, Karachi';
        $quote = app(DeliveryZoneService::class)->quote($business->fresh(), $outside);
        $this->assertTrue($quote['is_eligible'], 'Precondition: the default fee makes the unlisted area eligible.');
        $this->assertNull($quote['matched_zone_id']);

        $this->startDraft();
        $transaction = AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->sole();
        $cartFeeBefore = (float) $transaction->cart->delivery_fee;
        $llm = $this->script([ScriptedLlm::text('Please type your area.')]);

        $this->process($this->pin(['latitude' => 24.85, 'longitude' => 67.03, 'address' => $outside]));

        $after = $transaction->fresh();
        $this->assertNull($after->delivery_address, 'No automatic address change.');
        $this->assertNull($after->fulfillment_type);
        $this->assertSame($transaction->version, $after->version, 'The draft was not mutated.');
        $this->assertNull(app(OrderDraftService::class)->snapshot($after, $business->fresh())['delivery_fee'], 'No delivery fee assigned to the order.');
        $this->assertSame($cartFeeBefore, (float) $after->cart->fresh()->delivery_fee);
        $note = $llm->requests[0]['messages'][array_key_last($llm->requests[0]['messages'])]->parts[0]->text;
        $this->assertStringContainsString('could not be matched to a delivery area', $note);
        $this->assertStringContainsString('Ask the customer to type their area', $note);
        $this->assertStringNotContainsString('250', $note);
    }

    public function test_a_pin_outside_the_zones_is_accepted_only_under_explicit_global_coverage(): void
    {
        $business = $this->fixture->business;
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['delivery_fee' => 250, 'delivery_coverage_mode' => 'global'])])->save();
        $this->startDraft();
        $llm = $this->script([ScriptedLlm::text('Delivery fee Rs 250.')]);

        $this->process($this->pin(['latitude' => 24.85, 'longitude' => 67.03, 'address' => 'Plot 4, Saddar, Karachi']));

        $transaction = AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->sole();
        $this->assertSame('delivery', $transaction->fulfillment_type);
        $this->assertSame('Plot 4, Saddar, Karachi', $transaction->delivery_address);
        $note = $llm->requests[0]['messages'][array_key_last($llm->requests[0]['messages'])]->parts[0]->text;
        $this->assertStringContainsString('delivery fee 250', $note);
    }

    public function test_a_pin_never_silently_overrides_a_typed_address_or_pickup(): void
    {
        $this->startDraft(['fulfillment_type' => 'delivery', 'delivery_address' => 'House 5, DHA Phase 6, Karachi']);
        $llm = $this->script([ScriptedLlm::text('Which address should we use?')]);

        $this->process($this->pin(['latitude' => 24.92, 'longitude' => 67.09, 'address' => 'Block 7, Gulshan-e-Iqbal, Karachi']));

        $this->assertSame('House 5, DHA Phase 6, Karachi', AgentTransaction::sole()->delivery_address);
        $this->assertStringContainsString('conflicts with the delivery address already given', $llm->requests[0]['messages'][array_key_last($llm->requests[0]['messages'])]->parts[0]->text);

        $this->script([ScriptedLlm::tool('set_order_details', ['fulfillment_type' => 'pickup']), ScriptedLlm::text('Pickup then.')]);
        $this->process($this->text('pickup kar lunga'));
        $llm = $this->script([ScriptedLlm::text('Do you want delivery instead?')]);
        $this->process($this->pin(['latitude' => 24.92, 'longitude' => 67.09, 'address' => 'Block 7, Gulshan-e-Iqbal, Karachi']));
        $this->assertSame('pickup', AgentTransaction::sole()->fulfillment_type);
        $this->assertStringContainsString('the order is set to pickup', $llm->requests[0]['messages'][array_key_last($llm->requests[0]['messages'])]->parts[0]->text);
    }

    public function test_applying_a_pin_invalidates_an_outstanding_summary(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'delivery', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::text('Your address?'),
        ]);
        $this->process($this->text('1 coke delivery cash'));
        // A summary cannot exist yet without an address; the pin completes delivery and bumps the version.
        $version = AgentTransaction::sole()->version;
        $this->script([ScriptedLlm::text('Got it.')]);
        $this->process($this->pin(['latitude' => 24.92, 'longitude' => 67.09, 'address' => 'Gulshan-e-Iqbal Block 13']));
        $this->assertGreaterThan($version, AgentTransaction::sole()->version, 'Any later summary is priced for the pinned address.');
    }

    // ---- Checkpoint C: order status

    public function test_order_status_is_read_from_canonical_orders_for_this_customer_only(): void
    {
        $order = $this->placeOrder('cod');
        $llm = $this->script([ScriptedLlm::tool('get_order_status', []), ScriptedLlm::text('Your order is being prepared.')]);
        $order->forceFill(['status' => 'preparing'])->save();
        $this->process($this->text('mera order kahan hai?'));
        $active = $llm->lastToolResults(1)[0]['data']['active_orders'][0];
        $this->assertSame([$order->order_number, 'preparing', 'being prepared'], [$active['order_number'], $active['status'], $active['status_meaning']]);

        $order->forceFill(['status' => 'completed'])->save();
        $llm = $this->script([ScriptedLlm::tool('get_order_status', ['order_number' => strtolower($order->order_number)]), ScriptedLlm::text('It was completed.')]);
        $this->process($this->text("status of {$order->order_number}?"));
        $this->assertSame('completed', $llm->lastToolResults(1)[0]['data']['orders'][0]['status']);

        $other = Business::create(['name' => 'Other', 'slug' => 'other-'.Str::random(6), 'type' => 'restaurant', 'is_active' => true]);
        $otherCustomer = Customer::create(['business_id' => $other->id, 'name' => 'Other Customer', 'phone' => '+920000000778']);
        RestaurantOrder::create(['business_id' => $other->id, 'customer_id' => $otherCustomer->id, 'placed_at' => now(), 'order_number' => 'OP-7777', 'status' => 'new', 'fulfillment_type' => 'pickup', 'payment_method' => 'cod', 'payment_status' => 'pending', 'subtotal' => 1, 'delivery_fee' => 0, 'discount' => 0, 'total' => 1]);
        $llm = $this->script([ScriptedLlm::tool('get_order_status', ['order_number' => 'OP-7777']), ScriptedLlm::text('Not found.')]);
        $this->process($this->text('status of OP-7777?'));
        $this->assertSame('not_found', $llm->lastToolResults(1)[0]['status'], "Another tenant's order is never visible.");
    }

    public function test_order_status_without_orders_is_not_found(): void
    {
        $llm = $this->script([ScriptedLlm::tool('get_order_status', []), ScriptedLlm::text('No orders yet.')]);
        $this->process($this->text('order status?'));

        $this->assertSame('not_found', $llm->lastToolResults(1)[0]['status']);
    }
}
