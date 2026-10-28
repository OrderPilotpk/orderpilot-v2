<?php

namespace Tests\Feature;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A developer machine that shares a live WhatsApp number (the local pilot is on) talks to the allowlisted
 * testers only. Anyone else writing to that number gets no bot reply and nothing is sent from here.
 * The real Meta gateway is used with HTTP faked, so "nothing leaves" is asserted at the network boundary.
 */
class LocalRecipientGuardTest extends TestCase
{
    use RefreshDatabase;

    private const TESTER = '923111960100';

    private const STRANGER = '923000000999';

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out.1']]], 200)]);

        $this->business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $this->business->setFeatureOverride('meta_cloud_api', true);
        $this->business->save();
        WhatsAppConnection::create([
            'business_id' => $this->business->id, 'session_id' => (string) $this->business->id, 'transport' => 'meta_cloud',
            'meta_waba_id' => 'waba_guard', 'meta_phone_number_id' => 'pn_guard', 'phone_number_id' => 'pn_guard',
            'meta_access_token' => 'token_guard', 'display_phone_number' => '+920000000000', 'status' => 'connected',
        ]);

        $this->app['env'] = 'local';
        Config::set('agent.kernel.enabled', false);
        Config::set('agent.pilot', ['enabled' => true, 'environments' => ['local'], 'business_id' => (string) $this->business->id, 'numbers' => [self::TESTER]]);
    }

    /** @return array{0: Conversation, 1: Message} a customer conversation and its inbound message */
    private function customer(string $waId): array
    {
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Customer', 'phone' => '+'.$waId]);
        $conversation = Conversation::create([
            'business_id' => $this->business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai',
            'remote_jid' => "{$waId}@s.whatsapp.net", 'canonical_reply_jid' => "{$waId}@s.whatsapp.net",
        ]);
        $inbound = Message::create(['business_id' => $this->business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'menu', 'status' => 'received']);

        return [$conversation, $inbound];
    }

    private function legacyEngine(bool $expectCall): ChatbotEngine
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($expectCall ? $this->once() : $this->never())->method('respond')
            ->willReturn(['success' => true, 'reply' => 'legacy reply', 'used_tools' => []]);

        return $engine;
    }

    private function outboundAi(Conversation $conversation): Message
    {
        return Message::create([
            'business_id' => $this->business->id, 'conversation_id' => $conversation->id, 'direction' => 'outbound', 'sender_type' => 'ai',
            'content' => 'hello', 'status' => 'queued', 'client_message_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    private function send(Conversation $conversation, Message $message, string $waId): void
    {
        (new SendWhatsAppMessage((string) $this->business->id, "+{$waId}", 'hello', [
            'message_id' => (string) $message->id, 'client_message_id' => $message->client_message_id, 'conversation_id' => (string) $conversation->id, 'to_jid' => "{$waId}@s.whatsapp.net",
        ]))->handle(app(WhatsAppGateway::class));
    }

    public function test_a_stranger_gets_no_reply_and_the_existing_bot_is_not_even_called(): void
    {
        [$conversation, $inbound] = $this->customer(self::STRANGER);

        (new ProcessConversationMessage((string) $conversation->id, (string) $inbound->id))->handle($this->legacyEngine(false));

        $this->assertSame(0, Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_any_message_queued_for_a_stranger_is_suppressed_before_the_network(): void
    {
        [$conversation] = $this->customer(self::STRANGER);
        $message = $this->outboundAi($conversation);

        $this->send($conversation, $message, self::STRANGER);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('suppressed_local_recipient_not_allowlisted', $message->fresh()->metadata['failure_reason']);
        Http::assertNothingSent();
    }

    public function test_the_allowlisted_tester_is_served_and_sent_to_through_the_real_gateway(): void
    {
        [$conversation, $inbound] = $this->customer(self::TESTER);
        (new ProcessConversationMessage((string) $conversation->id, (string) $inbound->id))->handle($this->legacyEngine(true));

        $reply = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->firstOrFail();
        $this->assertNotSame('suppressed_local_recipient_not_allowlisted', $reply->metadata['failure_reason'] ?? null);

        $message = $this->outboundAi($conversation);
        $this->send($conversation, $message, self::TESTER);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/pn_guard/messages') && ($r['to'] ?? null) === self::TESTER);
        $this->assertNotSame('failed', $message->fresh()->status);
    }

    public function test_a_number_that_cannot_be_read_is_not_treated_as_allowlisted(): void
    {
        [$conversation] = $this->customer(self::TESTER);
        $conversation->forceFill(['remote_jid' => '12345@lid', 'canonical_reply_jid' => null])->save();

        $this->assertTrue(AgentKernelRouting::localRecipientBlocked($conversation->fresh()));
    }

    public function test_it_never_applies_outside_a_local_environment_or_with_the_pilot_off(): void
    {
        [$conversation, $inbound] = $this->customer(self::STRANGER);

        $this->app['env'] = 'staging';
        $this->assertFalse(AgentKernelRouting::localRecipientBlocked($conversation));
        $this->app['env'] = 'production';
        $this->assertFalse(AgentKernelRouting::localRecipientBlocked($conversation));

        $this->app['env'] = 'local';
        Config::set('agent.pilot.enabled', false);
        $this->assertFalse(AgentKernelRouting::localRecipientBlocked($conversation));

        // And a normal (non-local) deployment still replies to everyone, exactly as before.
        $this->app['env'] = 'testing';
        Config::set('agent.pilot.enabled', true);
        (new ProcessConversationMessage((string) $conversation->id, (string) $inbound->id))->handle($this->legacyEngine(true));
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
    }

    public function test_synthetic_test_conversations_are_never_blocked(): void
    {
        $conversation = Conversation::where('business_id', $this->business->id)->where('channel', 'test')->first();

        $this->assertNotNull($conversation);
        $this->assertFalse(AgentKernelRouting::localRecipientBlocked($conversation));
    }
}
