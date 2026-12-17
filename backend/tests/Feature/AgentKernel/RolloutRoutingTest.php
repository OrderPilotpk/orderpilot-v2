<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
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
 * The rollout mode (agent.rollout.mode) sends real customers of real businesses to the agent kernel, in any
 * environment, without the staging pilot's number allowlist. Off by default.
 */
class RolloutRoutingTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '923007776655';

    private const APP_SECRET = 'rollout_test_app_secret';

    private FixtureContext $fixture;

    private WhatsAppConnection $connection;

    private int $wamid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Config::set('services.meta.app_secret', self::APP_SECRET);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $this->fixture->business->setFeatureOverride('meta_cloud_api', true);
        $this->connection = $this->metaConnection($this->fixture->business, 'rollout_phone_id');
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        Config::set('agent.pilot', ['enabled' => false, 'environments' => [], 'business_id' => '', 'numbers' => []]);
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    private function metaConnection(Business $business, string $phoneNumberId): WhatsAppConnection
    {
        return WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => (string) $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => 'waba_'.$phoneNumberId,
            'meta_phone_number_id' => $phoneNumberId,
            'meta_access_token' => 'token_'.$phoneNumberId,
            'status' => 'connected',
        ]);
    }

    /** Posts a signed Meta webhook for one inbound text and returns the stored inbound message. */
    private function inbound(string $from, string $text): Message
    {
        $wamid = 'wamid.rollout.'.(++$this->wamid);
        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => 'waba_rollout_phone_id', 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => 'rollout_phone_id'],
                'contacts' => [['profile' => ['name' => 'Rollout Tester'], 'wa_id' => $from]],
                'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
            ]]]]],
        ]);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET),
        ], $body)->assertOk();

        return Message::where('whatsapp_message_id', $wamid)->firstOrFail();
    }

    /** Runs the queued conversation job the webhook dispatched, as the worker would. */
    private function process(Message $message, ?ChatbotEngine $legacy = null): void
    {
        $legacy ??= tap($this->createMock(ChatbotEngine::class), fn ($m) => $m->expects($this->never())->method('respond'));
        (new ProcessConversationMessage((string) $message->conversation_id, (string) $message->id))->handle($legacy);
    }

    private function legacyBot(): ChatbotEngine
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->once())->method('respond')->willReturn(['success' => true, 'reply' => 'legacy reply', 'used_tools' => []]);

        return $engine;
    }

    private function script(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    private function outbound(Conversation $conversation): array
    {
        return Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->orderBy('created_at')->get()->all();
    }

    private function mode(string $mode): void
    {
        Config::set('agent.rollout.mode', $mode);
    }

    private function metadata(Message $message): array
    {
        return $message->conversation->fresh()->metadata ?? [];
    }

    public function test_it_is_off_by_default_so_real_customers_stay_on_the_existing_bot(): void
    {
        $this->assertSame('off', Config::get('agent.rollout.mode'));
        $message = $this->inbound(self::CUSTOMER, 'menu please');
        $this->process($message, $this->legacyBot());

        $this->assertArrayNotHasKey('agent_architecture', $this->metadata($message));
    }

    public function test_mode_all_serves_a_real_customer_by_the_kernel_even_in_production(): void
    {
        $this->mode('all');
        $environment = (string) app()->environment();
        $this->app['env'] = 'production';
        $this->script([ScriptedLlm::text('Zinger Burger is Rs 550.')]);

        $message = $this->inbound(self::CUSTOMER, 'zinger kitne ka hai?');
        $this->process($message);

        $metadata = $this->metadata($message);
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $metadata['agent_architecture']);
        $this->assertSame(AgentKernelRouting::ROLLOUT, $metadata['agent_assigned_by']);
        $reply = $this->outbound($message->conversation)[0];
        $this->assertSame('Zinger Burger is Rs 550.', $reply->content);
        Queue::assertPushed(SendWhatsAppMessage::class, fn (SendWhatsAppMessage $job) => $job->content === 'Zinger Burger is Rs 550.');
        $this->app['env'] = $environment;
    }

    public function test_mode_all_also_assigns_a_whatsapp_web_qr_conversation_to_the_kernel(): void
    {
        $message = $this->inbound(self::CUSTOMER, 'menu please');
        $conversation = $message->conversation;
        $this->connection->update(['transport' => 'baileys']);
        $this->mode('all');

        AgentKernelRouting::assignRollout($conversation, AgentKernelRouting::rolloutConnection($conversation));

        $metadata = $conversation->fresh()->metadata;
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $metadata['agent_architecture']);
        $this->assertSame(AgentKernelRouting::ROLLOUT, $metadata['agent_assigned_by']);
    }

    public function test_opt_in_serves_only_businesses_a_superadmin_switched_on(): void
    {
        $this->mode('opt_in');
        $first = $this->inbound(self::CUSTOMER, 'menu please');
        AgentKernelRouting::assignRollout($first->conversation->fresh(), $this->connection);
        $this->assertArrayNotHasKey('agent_architecture', $this->metadata($first), 'Not opted in.');

        $this->fixture->business->setFeatureOverride('ai_kernel', true, 'launch pilot');
        $second = $this->inbound('923008881122', 'menu please');
        AgentKernelRouting::assignRollout($second->conversation->fresh(), $this->connection);
        $this->assertSame(AgentKernelRouting::ROLLOUT, $this->metadata($second)['agent_assigned_by']);
    }

    public function test_mode_all_skips_a_business_switched_off_and_a_business_that_is_inactive(): void
    {
        $this->mode('all');
        $this->fixture->business->setFeatureOverride('ai_kernel', false, 'kill switch');
        $off = $this->inbound(self::CUSTOMER, 'menu please');
        AgentKernelRouting::assignRollout($off->conversation->fresh(), $this->connection);
        $this->assertArrayNotHasKey('agent_architecture', $this->metadata($off));

        $this->fixture->business->setFeatureOverride('ai_kernel', null);
        $this->fixture->business->update(['is_active' => false]);
        $inactive = $this->inbound('923008881122', 'menu please');
        AgentKernelRouting::assignRollout($inactive->conversation->fresh(), $this->connection);
        $this->assertArrayNotHasKey('agent_architecture', $this->metadata($inactive));
    }

    public function test_the_kernel_flag_off_means_nobody_is_assigned_whatever_the_mode(): void
    {
        $this->mode('all');
        Config::set('agent.kernel.enabled', false);
        $message = $this->inbound(self::CUSTOMER, 'menu please');
        AgentKernelRouting::assignRollout($message->conversation->fresh(), $this->connection);

        $this->assertArrayNotHasKey('agent_architecture', $this->metadata($message));
    }

    public function test_a_conversation_with_a_legacy_order_in_progress_is_not_taken_over(): void
    {
        $this->mode('all');
        $message = $this->inbound(self::CUSTOMER, 'menu please');
        $cart = Cart::create(['business_id' => $this->fixture->business->id, 'conversation_id' => $message->conversation_id, 'customer_id' => $message->conversation->fresh()->customer_id, 'status' => 'active']);
        CartItem::create(['cart_id' => $cart->id, 'menu_item_id' => $this->item('Coke'), 'item_name_snapshot' => 'Coke', 'unit_price' => 120, 'quantity' => 1, 'line_total' => 120]);

        AgentKernelRouting::assignRollout($message->conversation->fresh(), $this->connection);

        $this->assertArrayNotHasKey('agent_architecture', $this->metadata($message));
    }

    public function test_a_kernel_conversation_is_never_handed_back_to_the_existing_bot_when_the_rollout_is_switched_off(): void
    {
        $this->mode('all');
        $this->script([ScriptedLlm::text('Hello!')]);
        $first = $this->inbound(self::CUSTOMER, 'hi');
        $this->process($first);
        $this->assertSame(AgentKernelRouting::ROLLOUT, $this->metadata($first)['agent_assigned_by']);

        $this->mode('off');
        $second = $this->inbound(self::CUSTOMER, 'one more thing');
        $this->process($second); // the legacy bot must not be called: process() asserts it

        $this->assertSame('needs_attention', $second->conversation->fresh()->ai_status);
    }
}
