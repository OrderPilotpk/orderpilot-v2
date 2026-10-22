<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\CommittedOrderVerifier;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\SetOrderDetailsTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FixedConsentClassifier;
use Tests\TestCase;

/**
 * The committed order must equal the confirmed summary line for line, not just
 * in its totals: createFromCart() reads the active cart itself, so any writer
 * that bypasses the agent's locks could otherwise substitute different items.
 */
class CommittedOrderIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    private function inbound(string $text): Message
    {
        return app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
    }

    private function context(Message $message): ToolContext
    {
        return new ToolContext($this->fixture->business, $this->fixture->conversation, (string) $message->id);
    }

    /** Builds the draft with the given lines/details, issues its summary, returns [confirmation id, confirming context]. */
    private function issued(array $lines, array $details): array
    {
        $context = $this->context($this->inbound('order please'));
        $this->assertSame('ok', app(AddToOrderTool::class)->execute(['lines' => $lines], $context)->status);
        $this->assertSame('ok', app(SetOrderDetailsTool::class)->execute($details, $context)->status);

        $checkout = app(CheckoutService::class);
        $request = $checkout->request($context);
        $summary = Message::create([
            'business_id' => $this->fixture->business->id, 'conversation_id' => $this->fixture->conversation->id,
            'client_message_id' => (string) Str::uuid(), 'direction' => 'outbound', 'sender_type' => 'ai',
            'content' => $request->summary_text, 'status' => 'sent',
        ]);
        $this->assertTrue($checkout->issue((string) $request->id, $summary));
        $this->travel(2)->seconds();

        return [(string) $request->id, $this->context($this->inbound('yes, place it'))];
    }

    public function test_an_equal_total_but_different_cart_cannot_be_committed(): void
    {
        [$confirmationId, $confirming] = $this->issued(
            [['item_id' => $this->item('Zinger Burger'), 'quantity' => 2]],
            ['fulfillment_type' => 'pickup', 'payment_method' => 'cod'],
        );
        $cartId = (string) AgentTransaction::firstOrFail()->cart_id;
        $fishAndChips = MenuItem::findOrFail($this->item('Fish and Chips'));

        // A writer outside the agent's locks swaps the contents after the fingerprint
        // check: 2 x Zinger Burger (Rs 1,100) becomes 1 x Fish and Chips (Rs 1,100).
        $this->app->instance(RestaurantOrderService::class, new class($cartId, $fishAndChips) extends RestaurantOrderService
        {
            public function __construct(private string $cartId, private MenuItem $replacement)
            {
                parent::__construct();
            }

            public function createFromCart(string $businessId, string $conversationId, array $params = [], ?string $idempotencyKey = null, ?ServerIssuedAuthorizationContext $serverAuthContext = null): array
            {
                CartItem::where('cart_id', $this->cartId)->update([
                    'menu_item_id' => $this->replacement->id,
                    'item_name_snapshot' => $this->replacement->name,
                    'unit_price' => 1100,
                    'quantity' => 1,
                    'line_total' => 1100,
                ]);

                return parent::createFromCart($businessId, $conversationId, $params, $idempotencyKey, $serverAuthContext);
            }
        });

        try {
            app(CheckoutService::class)->confirm($confirming, $confirmationId);
            $this->fail('An order whose items differ from the confirmed summary must not commit.');
        } catch (DraftChangeRejected $e) {
            $this->assertSame('ORDER_VERIFICATION_FAILED', $e->reasonCode);
        }

        $this->assertSame(0, RestaurantOrder::count(), 'The whole commit was rolled back.');
        $request = AgentConfirmationRequest::findOrFail($confirmationId);
        $this->assertNull($request->consumed_by_message_id);
        $this->assertSame(AgentConfirmationRequest::STATUS_ISSUED, $request->status);
        $this->assertSame(AgentTransaction::STATE_AWAITING_CONFIRMATION, AgentTransaction::firstOrFail()->state);
        $this->assertSame('active', Cart::findOrFail($cartId)->status, 'The cart was not converted.');
    }

    public function test_a_valid_order_with_variants_add_ons_deals_and_notes_still_commits(): void
    {
        [$confirmationId, $confirming] = $this->issued([
            ['item_id' => $this->item('Zinger Burger'), 'quantity' => 2, 'add_ons' => [['add_on_id' => $this->addOn('Zinger Burger', 'Extra Cheese')]], 'notes' => 'no onions'],
            ['item_id' => $this->item('Chicken Tikka Pizza'), 'variant_id' => $this->variant('Chicken Tikka Pizza', 'Large'), 'quantity' => 1],
            ['deal_id' => (string) MenuDeal::where('business_id', $this->fixture->business->id)->value('id'), 'quantity' => 1],
        ], ['fulfillment_type' => 'delivery', 'delivery_address' => 'House 12, Street 4, Gulshan-e-Iqbal, Karachi', 'payment_method' => 'cod']);

        $facts = app(CheckoutService::class)->confirm($confirming, $confirmationId);

        $order = RestaurantOrder::with('items')->sole();
        $request = AgentConfirmationRequest::findOrFail($confirmationId);
        $this->assertSame($order->order_number, $facts['order_number']);
        $this->assertCount(3, $order->items);
        $this->assertSame(1260.0 + 1900.0 + 3200.0 + 150.0, (float) $order->total);
        $this->assertStringContainsString("2 x Zinger Burger + Extra Cheese x2 = Rs 1,260\n  Note: no onions", $request->summary_text, 'The customer saw the note.');
        $this->assertSame('no onions', $order->items->firstWhere('item_name_snapshot', 'Zinger Burger')->special_instructions);
        $this->assertSame([], app(CommittedOrderVerifier::class)->mismatches($order, $request->summary), 'Committed contents equal the original summary.');
    }

    public function test_changing_notes_after_the_summary_cannot_commit_without_a_new_confirmation(): void
    {
        [$confirmationId, $confirming] = $this->issued(
            [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1, 'notes' => 'no onions']],
            ['fulfillment_type' => 'pickup', 'payment_method' => 'cod'],
        );

        // An out-of-band change to the notes, without a transaction version bump.
        CartItem::where('cart_id', AgentTransaction::firstOrFail()->cart_id)->update(['special_instructions' => 'extra onions']);

        try {
            app(CheckoutService::class)->confirm($confirming, $confirmationId);
            $this->fail('Changed notes must invalidate the summary.');
        } catch (DraftChangeRejected $e) {
            $this->assertSame('SUMMARY_STALE', $e->reasonCode);
        }
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNull(AgentConfirmationRequest::findOrFail($confirmationId)->consumed_by_message_id);
    }

    public function test_the_original_summary_is_the_reference_even_when_the_fingerprint_matches(): void
    {
        [$confirmationId, $confirming] = $this->issued(
            [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1, 'notes' => 'no onions']],
            ['fulfillment_type' => 'pickup', 'payment_method' => 'cod'],
        );
        $transaction = AgentTransaction::firstOrFail();
        CartItem::where('cart_id', $transaction->cart_id)->update(['special_instructions' => 'extra onions']);

        // Force the fingerprint to agree with the changed cart, so only the
        // comparison with the stored summary stands between it and a commit.
        $drafts = app(OrderDraftService::class);
        AgentConfirmationRequest::whereKey($confirmationId)->update(['fingerprint' => $drafts->fingerprint($drafts->snapshot($transaction->fresh(), $this->fixture->business))]);

        try {
            app(CheckoutService::class)->confirm($confirming, $confirmationId);
            $this->fail('The order must match the summary the customer was shown, not a regenerated one.');
        } catch (DraftChangeRejected $e) {
            $this->assertSame('ORDER_VERIFICATION_FAILED', $e->reasonCode);
        }
        $this->assertSame(0, RestaurantOrder::count(), 'Rolled back.');
        $request = AgentConfirmationRequest::findOrFail($confirmationId);
        $this->assertNull($request->consumed_by_message_id);
        $this->assertSame('no onions', $request->summary['lines'][0]['notes'], 'The issued summary is never rewritten.');
    }

    public function test_the_verifier_compares_complete_line_contents_not_just_totals(): void
    {
        [$confirmationId, $confirming] = $this->issued([
            ['item_id' => $this->item('Zinger Burger'), 'quantity' => 2, 'add_ons' => [['add_on_id' => $this->addOn('Zinger Burger', 'Extra Cheese')]], 'notes' => 'no onions'],
            ['item_id' => $this->item('Chicken Tikka Pizza'), 'variant_id' => $this->variant('Chicken Tikka Pizza', 'Large'), 'quantity' => 1],
        ], ['fulfillment_type' => 'delivery', 'delivery_address' => 'House 12, Street 4, Gulshan-e-Iqbal, Karachi', 'payment_method' => 'cod']);
        app(CheckoutService::class)->confirm($confirming, $confirmationId);

        $order = RestaurantOrder::with('items')->sole();
        $snapshot = AgentConfirmationRequest::findOrFail($confirmationId)->summary;
        $verifier = app(CommittedOrderVerifier::class);
        $zinger = fn (array $lines) => array_search('Zinger Burger', array_column($lines, 'name'), true);
        $pizza = fn (array $lines) => array_search('Chicken Tikka Pizza', array_column($lines, 'name'), true);

        // Line order is irrelevant.
        $reordered = $snapshot;
        $reordered['lines'] = array_reverse($snapshot['lines']);
        $this->assertSame([], $verifier->mismatches($order, $reordered));

        $variants = [
            'different variant' => function (&$s) use ($pizza) {
                $s['lines'][$pizza($s['lines'])]['variant'] = 'Medium';
            },
            'different item, same money' => function (&$s) use ($pizza) {
                $s['lines'][$pizza($s['lines'])]['menu_item_id'] = (string) Str::uuid();
            },
            'deal instead of item' => function (&$s) use ($pizza) {
                $line = &$s['lines'][$pizza($s['lines'])];
                $line['deal_id'] = $line['menu_item_id'];
                $line['menu_item_id'] = null;
            },
            'different quantity, same line total' => function (&$s) use ($pizza) {
                $line = &$s['lines'][$pizza($s['lines'])];
                $line['quantity'] = 2;
                $line['unit_price'] = 950.0;
            },
            'different add-on quantity' => function (&$s) use ($zinger) {
                $s['lines'][$zinger($s['lines'])]['add_ons'][0]['quantity'] = 1;
            },
            'missing add-on' => function (&$s) use ($zinger) {
                $s['lines'][$zinger($s['lines'])]['add_ons'] = [];
            },
            'different notes' => function (&$s) use ($zinger) {
                $s['lines'][$zinger($s['lines'])]['notes'] = 'extra spicy';
            },
            'extra line' => function (&$s) use ($pizza) {
                $s['lines'][] = $s['lines'][$pizza($s['lines'])];
            },
            'different address' => function (&$s) {
                $s['delivery_address'] = 'House 99, DHA';
            },
            'different fulfillment' => function (&$s) {
                $s['fulfillment_type'] = 'pickup';
            },
            'different payment' => function (&$s) {
                $s['payment_method'] = 'jazzcash';
            },
        ];
        foreach ($variants as $label => $mutate) {
            $altered = $snapshot;
            $mutate($altered);
            $this->assertNotSame([], $verifier->mismatches($order, $altered), "Expected a mismatch for: {$label}");
        }
    }

    public function test_equivalent_duplicate_lines_are_compared_as_a_multiset(): void
    {
        [$confirmationId, $confirming] = $this->issued(
            [['item_id' => $this->item('Coke'), 'quantity' => 1]],
            ['fulfillment_type' => 'pickup', 'payment_method' => 'cod'],
        );
        app(CheckoutService::class)->confirm($confirming, $confirmationId);
        $order = RestaurantOrder::with('items')->sole();
        $verifier = app(CommittedOrderVerifier::class);

        // Two identical lines in the order must be matched by two identical lines in the summary.
        $order->items()->create($order->items->first()->only(['menu_item_id', 'item_name_snapshot', 'unit_price', 'quantity', 'variant_name_snapshot', 'variant_price_adjustment', 'add_ons_snapshot', 'line_total']));
        $order->forceFill(['subtotal' => 240, 'total' => 240])->save();
        $order = $order->fresh('items');

        $snapshot = AgentConfirmationRequest::findOrFail($confirmationId)->summary;
        $snapshot['subtotal'] = 240.0;
        $snapshot['total'] = 240.0;
        $this->assertNotSame([], $verifier->mismatches($order, $snapshot), 'One summary line cannot account for two order lines.');

        $snapshot['lines'][] = $snapshot['lines'][0];
        $this->assertSame([], $verifier->mismatches($order, $snapshot));
    }

    private function variant(string $item, string $name): string
    {
        return (string) MenuItemVariant::where('item_id', $this->item($item))->where('name', $name)->value('id');
    }

    private function addOn(string $item, string $name): string
    {
        return (string) MenuItemAddOn::where('item_id', $this->item($item))->where('name', $name)->value('id');
    }
}
