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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * While the bot works on a reply, the customer's WhatsApp shows "typing…": one best-effort call to Meta for a real
 * Meta Cloud chat, never for test chats, and never able to stop the reply.
 */
class TypingIndicatorTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '923007776655';

    private const APP_SECRET = 'typing_test_app_secret';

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
        $this->connection = $this->metaConnection($this->fixture->business, 'typing_phone_id');
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        Config::set('agent.pilot', ['enabled' => false, 'environments' => [], 'business_id' => '', 'numbers' => []]);
        Config::set('agent.rollout.mode', 'all');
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
        $wamid = 'wamid.typing.'.(++$this->wamid);
        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => 'waba_typing_phone_id', 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => 'typing_phone_id'],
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

    private function typingCalls(): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), '/typing_phone_id/messages') && ($request->data()['typing_indicator'] ?? null) !== null)
            ->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_a_real_whatsapp_chat_gets_a_typing_indicator_on_the_customers_message(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true], 200)]);
        $this->script([ScriptedLlm::text('Zinger Burger is Rs 550.')]);

        $message = $this->inbound(self::CUSTOMER, 'zinger kitne ka hai?');
        $this->process($message);

        $calls = $this->typingCalls();
        $this->assertCount(1, $calls);
        $this->assertSame([
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $message->whatsapp_message_id,
            'typing_indicator' => ['type' => 'text'],
        ], $calls[0]->data());
        $this->assertSame('Bearer token_typing_phone_id', $calls[0]->header('Authorization')[0]);
        $this->assertStringContainsString('/v23.0/typing_phone_id/messages', $calls[0]->url());
        $this->assertSame('Zinger Burger is Rs 550.', $this->outbound($message->conversation)[0]->content);
    }

    public function test_the_reply_is_still_sent_when_meta_refuses_or_fails(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 100, 'message' => 'nope']], 400)]);
        $this->script([ScriptedLlm::text('Zinger Burger is Rs 550.')]);

        $message = $this->inbound(self::CUSTOMER, 'zinger kitne ka hai?');
        $this->process($message);

        $this->assertCount(1, $this->typingCalls());
        $this->assertSame('Zinger Burger is Rs 550.', $this->outbound($message->conversation)[0]->content);
    }

    public function test_a_network_error_does_not_stop_the_reply(): void
    {
        Http::fake(['graph.facebook.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout')]);
        $this->script([ScriptedLlm::text('Zinger Burger is Rs 550.')]);

        $message = $this->inbound(self::CUSTOMER, 'zinger kitne ka hai?');
        $this->process($message);

        $this->assertSame('Zinger Burger is Rs 550.', $this->outbound($message->conversation)[0]->content);
    }

    public function test_it_can_be_switched_off(): void
    {
        Config::set('services.meta.typing_indicator', false);
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true], 200)]);
        $this->script([ScriptedLlm::text('ok')]);

        $this->process($this->inbound(self::CUSTOMER, 'hi'));

        $this->assertCount(0, $this->typingCalls());
    }

    public function test_a_test_conversation_never_calls_meta(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true], 200)]);
        $this->script([ScriptedLlm::text('ok')]);
        $conversation = $this->fixture->conversation;
        AgentKernelRouting::pin($conversation);
        $inbound = app(\App\Services\ConversationService::class)->simulateCustomerMessage($conversation->fresh(), 'hi');
        $inbound->update(['whatsapp_message_id' => 'wamid.test.1']);

        $this->process($inbound);

        $this->assertCount(0, $this->typingCalls());
    }

    public function test_a_message_without_a_whatsapp_id_cannot_show_typing(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true], 200)]);
        $this->script([ScriptedLlm::text('ok')]);
        $message = $this->inbound(self::CUSTOMER, 'hi');
        $message->forceFill(['whatsapp_message_id' => null])->save();

        $this->process($message);

        $this->assertCount(0, $this->typingCalls());
    }
}
