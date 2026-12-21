<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * The boundary between the existing bot and the agent kernel (QA-WA-1, QA-WA-3, QA-WA-4): fresh legacy order state
 * keeps a conversation on the existing bot, stale state (idle more than agent.kernel.draft_idle_hours, or a
 * confirmation whose cart is gone) is closed and the conversation moves; a reset is a clean boundary; the kernel
 * never reads what the existing bot said before the move.
 */
class LegacyBoundaryMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '923007776655';

    private const APP_SECRET = 'legacy_boundary_secret';

    private FixtureContext $fixture;

    private int $wamid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Config::set('services.meta.app_secret', self::APP_SECRET);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $this->fixture->business->setFeatureOverride('meta_cloud_api', true);
        WhatsAppConnection::create([
            'business_id' => $this->fixture->business->id,
            'session_id' => (string) $this->fixture->business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => 'waba_boundary',
            'meta_phone_number_id' => 'boundary_phone',
            'meta_access_token' => 'token_boundary',
            'status' => 'connected',
        ]);
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        Config::set('agent.kernel.draft_idle_hours', 3);
        Config::set('agent.pilot', ['enabled' => false, 'environments' => [], 'business_id' => '', 'numbers' => []]);
        Config::set('agent.rollout.mode', 'off');
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    private function inbound(string $text, string $from = self::CUSTOMER): Message
    {
        $wamid = 'wamid.boundary.'.(++$this->wamid);
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba_boundary', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => 'boundary_phone'],
            'contacts' => [['profile' => ['name' => 'Boundary Tester'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET),
        ], $body)->assertOk();

        return Message::where('whatsapp_message_id', $wamid)->firstOrFail();
    }

    private function process(Message $message, ?ChatbotEngine $legacy = null): void
    {
        $legacy ??= tap($this->createMock(ChatbotEngine::class), fn ($m) => $m->expects($this->never())->method('respond'));
        (new ProcessConversationMessage((string) $message->conversation_id, (string) $message->id))->handle($legacy);
    }

    private function legacyBot(string $reply = 'legacy reply'): ChatbotEngine
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->method('respond')->willReturn(['success' => true, 'reply' => $reply, 'used_tools' => []]);

        return $engine;
    }

    private function script(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function legacyCart(Conversation $conversation): Cart
    {
        $cart = Cart::create(['business_id' => $conversation->business_id, 'conversation_id' => $conversation->id, 'customer_id' => $conversation->customer_id, 'status' => 'active', 'version' => 1]);
        CartItem::create(['cart_id' => $cart->id, 'menu_item_id' => (string) MenuItem::where('business_id', $conversation->business_id)->value('id'),
            'item_name_snapshot' => 'Zinger Burger', 'unit_price' => 550, 'quantity' => 1, 'line_total' => 550]);

        return $cart;
    }

    private function awaitConfirmation(Conversation $conversation, string $cartId): void
    {
        $conversation->forceFill(['metadata' => array_merge($conversation->metadata ?? [], ['pending_order_confirmation' => [
            'state' => OrderConfirmationGuard::STATE_AWAITING, 'cart_id' => $cartId, 'created_at' => now()->toIso8601String(), 'prompt_issued_at' => now()->toIso8601String(),
        ]])])->save();
    }

    private function lastOutbound(Conversation $conversation): ?Message
    {
        return Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->latest('created_at')->first();
    }

    public function test_a_stale_awaiting_confirmation_with_an_active_cart_is_closed_and_the_conversation_moves(): void
    {
        $first = $this->inbound('1 zinger');
        $conversation = $first->conversation->fresh();
        $cart = $this->legacyCart($conversation);
        $this->awaitConfirmation($conversation, (string) $cart->id);

        $this->travel(4)->hours();
        Config::set('agent.rollout.mode', 'all');
        $this->script([ScriptedLlm::text('Welcome back!')]);
        $this->process($this->inbound('yes'));

        $fresh = $conversation->fresh();
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $fresh->metadata['agent_architecture'] ?? null);
        $this->assertArrayNotHasKey('pending_order_confirmation', $fresh->metadata);
        $this->assertSame('abandoned', $cart->fresh()->status);
        $this->assertSame(2, (int) $cart->fresh()->version);
        $this->assertSame('agent_kernel_v1', $this->lastOutbound($conversation)->metadata['architecture'] ?? null);
    }

    public function test_an_awaiting_confirmation_whose_cart_is_gone_never_keeps_the_conversation_on_the_existing_bot(): void
    {
        // QA-WA-1 repro: reset and two days of silence used to leave this conversation on the existing bot for good.
        $first = $this->inbound('hi');
        $this->awaitConfirmation($first->conversation->fresh(), 'not-a-cart');
        Config::set('agent.rollout.mode', 'all');

        $this->script([ScriptedLlm::text('Hello!')]);
        $next = $this->inbound('hi, menu please');
        $this->process($next);

        $metadata = $next->conversation->fresh()->metadata;
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $metadata['agent_architecture'] ?? null);
        $this->assertArrayNotHasKey('pending_order_confirmation', $metadata);
    }

    public function test_a_fresh_legacy_order_stays_with_the_existing_bot(): void
    {
        $first = $this->inbound('1 zinger');
        $conversation = $first->conversation->fresh();
        $cart = $this->legacyCart($conversation);
        $this->awaitConfirmation($conversation, (string) $cart->id);

        $this->travel(2)->hours();
        Config::set('agent.rollout.mode', 'all');
        $this->process($this->inbound('ok'), $this->legacyBot());

        $fresh = $conversation->fresh();
        $this->assertArrayNotHasKey('agent_architecture', $fresh->metadata ?? []);
        $this->assertSame(OrderConfirmationGuard::STATE_AWAITING, $fresh->metadata['pending_order_confirmation']['state'] ?? null);
        $this->assertSame('active', $cart->fresh()->status);
    }

    public function test_a_recent_customer_message_keeps_an_older_legacy_cart_fresh(): void
    {
        $first = $this->inbound('1 zinger');
        $conversation = $first->conversation->fresh();
        $cart = $this->legacyCart($conversation);
        $this->travel(2)->hours();
        $this->process($this->inbound('delivery to DHA'), $this->legacyBot());

        $this->travel(2)->hours(); // cart 4 h old, last customer message 2 h ago
        Config::set('agent.rollout.mode', 'all');
        $this->process($this->inbound('kitni der lagay gi?'), $this->legacyBot());

        $this->assertArrayNotHasKey('agent_architecture', $conversation->fresh()->metadata ?? []);
        $this->assertSame('active', $cart->fresh()->status);
    }

    public function test_clear_on_a_stale_legacy_cart_is_answered_by_the_kernel(): void
    {
        // QA-WA-3 repro: a stale cart kept the chat on the existing bot, including its "clear" reply.
        $first = $this->inbound('1 zinger');
        $conversation = $first->conversation->fresh();
        $cart = $this->legacyCart($conversation);
        $otherConversationCart = $this->legacyCart($this->inbound('hi', '923001112233')->conversation->fresh());

        $this->travel(4)->hours();
        Config::set('agent.rollout.mode', 'all');
        $this->process($this->inbound('clear'));

        $this->assertSame(AgentKernelRouting::KERNEL_V1, $conversation->fresh()->metadata['agent_architecture'] ?? null);
        $this->assertSame('abandoned', $cart->fresh()->status);
        $this->assertSame('active', $otherConversationCart->fresh()->status, 'another conversation\'s cart is untouched');
        $reply = $this->lastOutbound($conversation);
        $this->assertSame('agent_kernel_v1', $reply->metadata['architecture'] ?? null);
        $this->assertNotSame(ConversationSessionManager::RESET_ACKNOWLEDGEMENT, $reply->content);
    }

    public function test_a_reset_on_a_fresh_legacy_order_clears_the_confirmation_and_moves_the_conversation_after_it(): void
    {
        $first = $this->inbound('1 zinger');
        $conversation = $first->conversation->fresh();
        $cart = $this->legacyCart($conversation);
        $this->awaitConfirmation($conversation, (string) $cart->id);
        Config::set('agent.rollout.mode', 'all');

        // Fresh order: the existing bot answers the reset, then the conversation moves at that clean boundary.
        $this->process($this->inbound('clear'), $this->legacyBot());
        $this->assertSame(ConversationSessionManager::RESET_ACKNOWLEDGEMENT, $this->lastOutbound($conversation)->content);
        $metadata = $conversation->fresh()->metadata;
        $this->assertArrayNotHasKey('pending_order_confirmation', $metadata);
        $this->assertSame('abandoned', $cart->fresh()->status);
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $metadata['agent_architecture'] ?? null);

        $this->travel(1)->minutes();
        $this->script([ScriptedLlm::text('Hello again!')]);
        $this->process($this->inbound('menu?'));
        $this->assertSame('agent_kernel_v1', $this->lastOutbound($conversation)->metadata['architecture'] ?? null);
    }

    public function test_the_reset_command_clears_a_pending_legacy_confirmation(): void
    {
        $message = $this->inbound('hi');
        $conversation = $message->conversation->fresh();
        $this->awaitConfirmation($conversation, (string) $this->legacyCart($conversation)->id);

        app(ConversationSessionManager::class)->handleResetCommand($conversation, $message);

        $this->assertArrayNotHasKey('pending_order_confirmation', $conversation->fresh()->metadata);
    }

    public function test_the_kernel_does_not_read_what_the_existing_bot_said_before_the_move(): void
    {
        // QA-WA-4: legacy-era statements stay out of the kernel's context.
        $this->process($this->inbound('COD available hai?'), $this->legacyBot('Sorry, COD is off right now.'));
        $this->assertNotNull(Message::where('content', 'Sorry, COD is off right now.')->first());

        $this->travel(1)->minutes();
        Config::set('agent.rollout.mode', 'all');
        $llm = $this->script([ScriptedLlm::text('Yes, cash on delivery is available.')]);
        $move = $this->inbound('cash on delivery please');
        $this->process($move);

        $this->assertSame(AgentKernelRouting::KERNEL_V1, $move->conversation->fresh()->metadata['agent_architecture'] ?? null);
        $texts = [];
        foreach ($llm->requests[0]['messages'] as $msg) {
            foreach ($msg->parts as $part) {
                $texts[] = (string) ($part->text ?? '');
            }
        }
        $this->assertContains('cash on delivery please', $texts);
        $this->assertNotContains('Sorry, COD is off right now.', $texts);
        $this->assertNotContains('COD available hai?', $texts);
    }

    public function test_the_pilot_closes_stale_legacy_state_too_and_a_retry_changes_nothing(): void
    {
        Config::set('agent.pilot', ['enabled' => true, 'environments' => ['testing'], 'business_id' => (string) $this->fixture->business->id, 'numbers' => [self::CUSTOMER]]);
        $first = $this->inbound('1 zinger');
        $conversation = $first->conversation->fresh();
        $cart = $this->legacyCart($conversation);

        $this->travel(4)->hours();
        $next = $this->inbound('hello?');
        $fresh = $next->conversation->fresh();
        AgentKernelRouting::assignPilot($fresh, AgentKernelRouting::pilotConnection($fresh), $next);

        $metadata = $conversation->fresh()->metadata;
        $this->assertSame(AgentKernelRouting::STAGING_PILOT, $metadata['agent_assigned_by'] ?? null);
        $this->assertSame('abandoned', $cart->fresh()->status);
        $this->assertSame($next->created_at->toIso8601String(), $metadata['ai_session_started_at']);

        // A retried job for the same message: already assigned, nothing changes.
        $this->travel(1)->minutes();
        $again = $conversation->fresh();
        AgentKernelRouting::assignPilot($again, AgentKernelRouting::pilotConnection($again), $next);
        $this->assertSame($metadata, $conversation->fresh()->metadata);
        $this->assertSame(2, (int) $cart->fresh()->version);
    }
}
