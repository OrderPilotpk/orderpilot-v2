<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\CustomerNotices;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiRun;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * WhatsApp customers send reactions, stickers, shared locations and contacts. A reaction or sticker is ignored
 * (no reply, no flag), a shared location reaches the bot as an address it can read, and a type the bot cannot
 * read gets one polite note instead of a failure that flags the chat.
 */
class NonTextMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '923007770011';

    private const APP_SECRET = 'non_text_test_secret';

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
            'business_id' => $this->fixture->business->id, 'session_id' => (string) $this->fixture->business->id, 'transport' => 'meta_cloud',
            'meta_waba_id' => 'waba_nt', 'meta_phone_number_id' => 'nt_phone_id', 'meta_access_token' => 'token_nt', 'status' => 'connected',
        ]);
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        Config::set('agent.rollout.mode', 'all');
        $this->app->instance(ConsentClassifier::class, new FixedConsentClassifier);
    }

    private function send(array $message): ?Message
    {
        $wamid = 'wamid.nt.'.(++$this->wamid);
        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => 'waba_nt', 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => 'nt_phone_id'],
                'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => self::CUSTOMER]],
                'messages' => [['from' => self::CUSTOMER, 'id' => $wamid, 'timestamp' => (string) now()->timestamp] + $message],
            ]]]]],
        ]);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET),
        ], $body)->assertOk();

        return Message::where('whatsapp_message_id', $wamid)->first();
    }

    private function process(Message $message): ?Message
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        (new ProcessConversationMessage((string) $message->conversation_id, (string) $message->id))->handle($engine);

        return Message::where('conversation_id', $message->conversation_id)->where('direction', 'outbound')->latest('created_at')->first();
    }

    public function test_a_reaction_and_a_sticker_are_ignored(): void
    {
        $this->assertNull($this->send(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.x', 'emoji' => "\u{1F44D}"]]));
        $this->assertNull($this->send(['type' => 'sticker', 'sticker' => ['id' => 'media_1', 'mime_type' => 'image/webp']]));

        $this->assertSame(0, Message::count());
        Queue::assertNotPushed(ProcessConversationMessage::class);
    }

    public function test_a_shared_location_reaches_the_bot_as_an_address_it_can_read(): void
    {
        $message = $this->send(['type' => 'location', 'location' => ['latitude' => 25.3960, 'longitude' => 68.3578, 'name' => 'Hyderabad Homes', 'address' => 'Latifabad Unit 7']]);

        $this->assertNotNull($message);
        $this->assertSame('My location: Hyderabad Homes, Latifabad Unit 7 https://maps.google.com/?q=25.396,68.3578', $message->content);
        Queue::assertPushed(ProcessConversationMessage::class);

        $llm = new ScriptedLlm([ScriptedLlm::text('Thanks, I have your location.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $reply = $this->process($message);

        $this->assertSame('Thanks, I have your location.', $reply->content);
        $this->assertStringContainsString('Latifabad Unit 7', json_encode($llm->requests[0]['messages']));
    }

    public function test_a_location_without_a_name_still_carries_the_map_link(): void
    {
        $message = $this->send(['type' => 'location', 'location' => ['latitude' => 24.86, 'longitude' => 67.01]]);

        $this->assertSame('My location: https://maps.google.com/?q=24.86,67.01', $message->content);
    }

    public function test_a_type_the_bot_cannot_read_gets_a_polite_note_and_the_chat_is_not_flagged(): void
    {
        $message = $this->send(['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Ali']]]]);
        $this->assertNotNull($message);

        $reply = $this->process($message);

        $this->assertNotNull($reply);
        $this->assertSame(CustomerNotices::text('unsupported_message', 'english'), $reply->content);
        $this->assertNotSame('needs_attention', $message->conversation->fresh()->ai_status);
        $this->assertSame('completed', AiRun::where('message_id', $message->id)->value('status'));
    }
}
