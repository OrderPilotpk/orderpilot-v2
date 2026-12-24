<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\SetOrderDetailsTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakePlanEntitlementSource;
use Tests\Support\FixedConsentClassifier;
use Tests\TestCase;

/** order_placement: the new agent checkout refuses NEW order creation inside its transaction when the feature is not entitled. */
class OrderPlacementEnforcementTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    private function context(Message $message): ToolContext
    {
        return new ToolContext($this->fixture->business->fresh(), $this->fixture->conversation, (string) $message->id);
    }

    private function inbound(string $text): Message
    {
        return app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
    }

    /** @return array{0: string, 1: ToolContext} confirmation id and the confirming turn's context */
    private function issued(): array
    {
        $item = (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', 'Zinger Burger')->value('id');
        $context = $this->context($this->inbound('order please'));
        $this->assertSame('ok', app(AddToOrderTool::class)->execute(['lines' => [['item_id' => $item, 'quantity' => 1]]], $context)->status);
        $this->assertSame('ok', app(SetOrderDetailsTool::class)->execute(['fulfillment_type' => 'delivery', 'delivery_address' => 'House 12, Street 4, Gulshan-e-Iqbal, Karachi', 'payment_method' => 'cod'], $context)->status);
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

    private function cohort(string $cohort, ?array $features = []): void
    {
        $business = $this->fixture->business;
        if ($cohort === 'monthly') {
            $this->addHistory($business, 1, 'monthly_subscription', now()->subDay());
            FakePlanEntitlementSource::bind($features);
        } elseif ($cohort === 'payg') {
            $this->markPrepaid($business);
            FakePlanEntitlementSource::bind([]);
        }
    }

    public function test_monthly_plan_without_order_placement_refuses_the_commit_and_keeps_the_draft(): void
    {
        $this->cohort('monthly', ['ai_bot']);
        [$id, $confirming] = $this->issued();

        try {
            app(CheckoutService::class)->confirm($confirming, $id);
            $this->fail('A plan without order_placement must not create the order.');
        } catch (DraftChangeRejected $e) {
            $this->assertSame('ORDER_PLACEMENT_DISABLED', $e->reasonCode);
            $this->assertSame('FEATURE_NOT_IN_PLAN', $e->details['reason']);
        }

        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNull(AgentConfirmationRequest::findOrFail($id)->consumed_by_message_id, 'nothing was consumed');
        $this->assertSame(AgentTransaction::STATE_OPEN, AgentTransaction::firstOrFail()->state, 'the draft is kept for a human or a later plan');
    }

    public function test_monthly_plan_with_order_placement_commits(): void
    {
        $this->cohort('monthly', ['ai_bot', 'order_placement']);
        [$id, $confirming] = $this->issued();

        app(CheckoutService::class)->confirm($confirming, $id);
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_the_gate_is_inside_the_transaction_so_a_plan_change_between_summary_and_confirm_is_honoured(): void
    {
        $this->cohort('monthly', ['ai_bot', 'order_placement']);
        [$id, $confirming] = $this->issued();
        FakePlanEntitlementSource::bind(['ai_bot']);   // the plan lost the feature after the summary was shown

        $this->expectException(DraftChangeRejected::class);
        try {
            app(CheckoutService::class)->confirm($confirming, $id);
        } finally {
            $this->assertSame(0, RestaurantOrder::count());
        }
    }

    public function test_payg_commits_whatever_a_plan_source_says(): void
    {
        $this->cohort('payg');
        [$id, $confirming] = $this->issued();

        app(CheckoutService::class)->confirm($confirming, $id);
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_legacy_weekly_commits_unchanged(): void
    {
        $this->cohort('legacy');
        FakePlanEntitlementSource::bind([]);
        [$id, $confirming] = $this->issued();

        app(CheckoutService::class)->confirm($confirming, $id);
        $this->assertSame(1, RestaurantOrder::count());
    }
}
