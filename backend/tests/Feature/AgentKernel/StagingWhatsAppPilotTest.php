<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeWhatsAppGateway;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Real Meta Cloud API inbound messages reach the agent kernel only for the
 * staging pilot's one business and allowlisted numbers; everything else stays
 * on the existing bot, and kernel-owned conversations are never handed back.
 */
class StagingWhatsAppPilotTest extends TestCase
{
    use RefreshDatabase;

    private const PILOT_NUMBER = '923009998877';

    private const OTHER_NUMBER = '923001112233';

    private const APP_SECRET = 'pilot_test_app_secret';

    private FixtureContext $fixture;

    private WhatsAppConnection $connection;

    private int $wamid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Config::set('services.meta.app_secret', self::APP_SECRET);

        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $business = $this->fixture->business;
        $business->setFeatureOverride('meta_cloud_api', true);
        $this->connection = $this->metaConnection($business, 'pilot_phone_id');

        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        Config::set('agent.pilot', [
            'enabled' => true,
            'environments' => [(string) app()->environment()],
            'business_id' => (string) $business->id,
            'numbers' => [self::PILOT_NUMBER],
        ]);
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
    private function inbound(string $from, string $text, string $phoneNumberId = 'pilot_phone_id', ?string $wamid = null): Message
    {
        return $this->inboundRaw($from, ['type' => 'text', 'text' => ['body' => $text]], $phoneNumberId, $wamid);
    }

    /** Posts a signed Meta webhook carrying one inbound message of any type. */
    private function inboundRaw(string $from, array $message, string $phoneNumberId = 'pilot_phone_id', ?string $wamid = null): Message
    {
        $wamid ??= 'wamid.pilot.'.(++$this->wamid);
        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => 'waba_'.$phoneNumberId, 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => $phoneNumberId],
                'contacts' => [['profile' => ['name' => 'Pilot Tester'], 'wa_id' => $from]],
                'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp] + $message],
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

    public function test_an_allowlisted_number_is_served_by_the_kernel_through_the_existing_whatsapp_job(): void
    {
        $this->script([ScriptedLlm::text('Zinger Burger is Rs 550.')]);
        $message = $this->inbound(self::PILOT_NUMBER, 'zinger kitne ka hai?');
        $this->process($message);

        $conversation = $message->conversation->fresh();
        $this->assertFalse($conversation->isTest());
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $conversation->metadata['agent_architecture']);
        $this->assertSame(AgentKernelRouting::STAGING_PILOT, $conversation->metadata['agent_assigned_by']);

        [$reply] = $this->outbound($conversation);
        $this->assertSame('Zinger Burger is Rs 550.', $reply->content);
        $this->assertSame('queued', $reply->status, 'Delivered only once WhatsApp accepts it.');
        Queue::assertPushed(SendWhatsAppMessage::class, fn (SendWhatsAppMessage $job) => $job->toPhone === self::PILOT_NUMBER.'@s.whatsapp.net'
            && $job->content === 'Zinger Burger is Rs 550.'
            && $job->options['client_message_id'] === $reply->client_message_id
            && $job->businessId === (string) $this->fixture->business->id);
    }

    public function test_other_numbers_other_businesses_and_production_stay_on_the_existing_bot(): void
    {
        // A number that is not allowlisted, on the pilot business.
        $other = $this->inbound(self::OTHER_NUMBER, 'menu please');
        $this->process($other, $this->legacyBot());
        $this->assertArrayNotHasKey('agent_architecture', $other->conversation->fresh()->metadata ?? []);

        // An allowlisted number writing to a different business.
        $otherBusiness = Business::create(['name' => 'Other Resto', 'slug' => 'other-resto-'.Str::random(6), 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => true, 'metadata' => ['ai_enabled' => true]]);
        $otherBusiness->setFeatureOverride('meta_cloud_api', true);
        $this->metaConnection($otherBusiness, 'other_phone_id');
        $foreign = $this->inbound(self::PILOT_NUMBER, 'menu please', 'other_phone_id');
        $this->assertSame((string) $otherBusiness->id, (string) $foreign->business_id);
        AgentKernelRouting::assignPilot($foreign->conversation->fresh(), WhatsAppConnection::where('meta_phone_number_id', 'other_phone_id')->first());
        $this->assertArrayNotHasKey('agent_architecture', $foreign->conversation->fresh()->metadata ?? []);

        // Production never assigns, even if listed in the environment allowlist.
        $environment = (string) app()->environment();
        Config::set('agent.pilot.environments', ['production', $environment]);
        $this->app['env'] = 'production';
        $production = $this->inbound(self::PILOT_NUMBER, 'menu please');
        AgentKernelRouting::assignPilot($production->conversation->fresh(), $this->connection);
        $this->assertArrayNotHasKey('agent_architecture', $production->conversation->fresh()->metadata ?? []);
        $this->assertFalse(AgentKernelRouting::pilotCovers($production->conversation->fresh()));
        $this->app['env'] = $environment;
    }

    public function test_a_conversation_with_a_legacy_order_in_progress_is_not_taken_over(): void
    {
        // The existing bot started a cart for this customer before the number was allowlisted.
        Config::set('agent.pilot.numbers', []);
        $first = $this->inbound(self::PILOT_NUMBER, '1 zinger');
        $conversation = $first->conversation;
        $cart = Cart::create(['business_id' => $conversation->business_id, 'conversation_id' => $conversation->id, 'customer_id' => $conversation->customer_id, 'status' => 'active']);
        $cart->items()->create(['menu_item_id' => $this->item('Zinger Burger'), 'item_name_snapshot' => 'Zinger Burger', 'quantity' => 1, 'unit_price' => 550, 'line_total' => 550]);

        Config::set('agent.pilot.numbers', [self::PILOT_NUMBER]);
        $next = $this->inbound(self::PILOT_NUMBER, 'aur 1 coke');
        $this->process($first, $this->legacyBot());
        $this->process($next, $this->legacyBot());

        $this->assertArrayNotHasKey('agent_architecture', $conversation->fresh()->metadata ?? []);
    }

    public function test_the_kill_switch_suspends_kernel_conversations_instead_of_handing_them_to_the_existing_bot(): void
    {
        $this->script([ScriptedLlm::text('Hi!')]);
        $this->process($this->inbound(self::PILOT_NUMBER, 'hi'));
        $conversation = Conversation::where('remote_jid', self::PILOT_NUMBER.'@s.whatsapp.net')->firstOrFail();
        $this->assertTrue(AgentKernelRouting::handles($conversation->fresh()));

        foreach ([
            'pilot off' => fn () => Config::set('agent.pilot.enabled', false),
            'kernel off' => fn () => Config::set('agent.kernel.enabled', false),
            'number removed' => fn () => Config::set('agent.pilot.numbers', []),
        ] as $label => $switchOff) {
            $restore = Config::get('agent');
            $switchOff();
            $conversation->forceFill(['ai_status' => 'idle'])->save();
            $before = count($this->outbound($conversation));

            $this->process($this->inbound(self::PILOT_NUMBER, 'are you there?'));

            $fresh = $conversation->fresh();
            $this->assertTrue(AgentKernelRouting::isSuspended($fresh), $label);
            $this->assertSame('needs_attention', $fresh->ai_status, "{$label}: the team is alerted");
            $this->assertCount($before, $this->outbound($conversation), "{$label}: no reply from either architecture");
            $this->assertSame(AgentKernelRouting::KERNEL_V1, $fresh->metadata['agent_architecture'], "{$label}: ownership is kept");
            Config::set('agent', $restore);
        }
    }

    public function test_whatsapp_checkout_sends_the_summary_first_and_confirms_only_after_whatsapp_accepted_it(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 2]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Shall I place it?'),
        ]);
        $this->process($this->inbound(self::PILOT_NUMBER, '2 zinger, pickup, cash'));
        $conversation = Conversation::where('remote_jid', self::PILOT_NUMBER.'@s.whatsapp.net')->firstOrFail();
        $request = AgentConfirmationRequest::where('conversation_id', $conversation->id)->sole();

        [$summary, $reply] = $this->outbound($conversation);
        $this->assertTrue($summary->metadata['is_checkout_summary']);
        $this->assertSame('queued', $summary->status);
        Queue::assertPushedWithChain(SendWhatsAppMessage::class, [SendWhatsAppMessage::class]);
        Queue::assertPushed(SendWhatsAppMessage::class, function (SendWhatsAppMessage $job) use ($summary, $reply) {
            $next = unserialize($job->chained[0]);

            return $job->options['client_message_id'] === $summary->client_message_id
                && $next->options['client_message_id'] === $reply->client_message_id;
        });

        // The customer says yes before WhatsApp accepted the summary: nothing is placed.
        $this->travel(2)->seconds();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Not yet.')]);
        $this->process($this->inbound(self::PILOT_NUMBER, 'yes'));
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNull($request->fresh()->consumed_by_message_id);

        // WhatsApp accepted the summary (as SendWhatsAppMessage records it): the next yes places one order.
        $summary->update(['status' => 'sent', 'whatsapp_message_id' => 'wamid.out.summary']);
        $this->travel(2)->seconds();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Placed.')]);
        $yes = $this->inbound(self::PILOT_NUMBER, 'yes place it', wamid: 'wamid.pilot.final-yes');
        $this->process($yes);
        $this->assertSame(1, RestaurantOrder::count());
        $this->assertSame((string) $yes->id, (string) $request->fresh()->consumed_by_message_id);

        // Meta re-delivers the same webhook, and the worker retries the job: still one order, no new reply.
        $outboundBefore = count($this->outbound($conversation));
        if (DB::connection()->getDriverName() !== 'pgsql') {
            // On PostgreSQL the caught duplicate-event insert would abort RefreshDatabase's wrapping
            // transaction; real re-delivery there is covered by PostgresInboundIdempotencyConcurrencyTest.
            $this->inbound(self::PILOT_NUMBER, 'yes place it', wamid: 'wamid.pilot.final-yes');
        }
        $this->assertSame(1, Message::where('whatsapp_message_id', 'wamid.pilot.final-yes')->count());
        $this->process($yes);
        $this->assertSame(1, RestaurantOrder::count());
        $this->assertCount($outboundBefore, $this->outbound($conversation));
    }

    public function test_human_takeover_still_silences_the_kernel(): void
    {
        $this->script([ScriptedLlm::text('Hi!')]);
        $first = $this->inbound(self::PILOT_NUMBER, 'hi');
        $this->process($first);
        $conversation = $first->conversation->fresh();
        $conversation->update(['handling_mode' => 'human']);
        $before = count($this->outbound($conversation));

        $this->process($this->inbound(self::PILOT_NUMBER, 'hello?'));

        $this->assertCount($before, $this->outbound($conversation));
    }

    /** @var array<int, true> Queued send jobs already executed by runOutbound() */
    private array $ran = [];

    /**
     * Executes every queued SendWhatsAppMessage with the given gateway, each chain in
     * order, exactly as a worker does: the next chained job runs once handle() returns.
     */
    private function runOutbound(FakeWhatsAppGateway $gateway): void
    {
        $this->app->instance(WhatsAppGateway::class, $gateway);
        foreach (Queue::pushed(SendWhatsAppMessage::class) as $job) {
            if (isset($this->ran[spl_object_id($job)])) {
                continue;
            }
            $this->ran[spl_object_id($job)] = true;
            $job->handle($gateway);
            foreach ($job->chained as $serialized) {
                unserialize($serialized)->handle($gateway);
            }
        }
    }

    /** One kernel checkout turn on WhatsApp: returns [summary, reply, confirmation request]. */
    private function queuedCheckout(): array
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Shall I place it?'),
        ]);
        $this->process($this->inbound(self::PILOT_NUMBER, '1 zinger, pickup, cash'));
        $conversation = Conversation::where('remote_jid', self::PILOT_NUMBER.'@s.whatsapp.net')->firstOrFail();
        [$summary, $reply] = $this->outbound($conversation);

        return [$summary, $reply, AgentConfirmationRequest::where('conversation_id', $conversation->id)->sole()];
    }

    public function test_an_accepted_summary_is_followed_by_the_reply(): void
    {
        [$summary, $reply] = $this->queuedCheckout();
        $this->assertSame([(string) $summary->id], $reply->metadata['requires_sent_message_ids']);

        $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::accepted()]);
        $this->runOutbound($gateway);

        $this->assertSame([$summary->client_message_id, $reply->client_message_id], array_column($gateway->sent, 'client_message_id'), 'Summary first, then the reply.');
        $this->assertSame(self::PILOT_NUMBER.'@s.whatsapp.net', $gateway->sent[0]['to']);
        $this->assertSame(['sent', 'sent'], [$summary->fresh()->status, $reply->fresh()->status]);
    }

    public function test_a_permanently_failed_summary_suppresses_the_confirmation_prompt(): void
    {
        [$summary, $reply, $request] = $this->queuedCheckout();

        $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::rejected(), FakeWhatsAppGateway::accepted()]);
        $this->runOutbound($gateway);

        $this->assertCount(1, $gateway->sent, 'Only the summary reached the gateway.');
        $this->assertSame('failed', $summary->fresh()->status);
        $this->assertSame('failed', $reply->fresh()->status);
        $this->assertSame('prerequisite_message_not_sent', $reply->fresh()->metadata['failure_reason']);
        $this->assertSame('needs_attention', $summary->conversation->fresh()->ai_status);

        // Even if the customer answers anyway, the undelivered summary cannot be confirmed.
        $this->travel(2)->seconds();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Not placed.')]);
        $this->process($this->inbound(self::PILOT_NUMBER, 'yes'));
        $this->assertSame(0, RestaurantOrder::count());
    }

    public function test_an_uncertain_summary_send_suppresses_the_confirmation_prompt(): void
    {
        [$summary, $reply, $request] = $this->queuedCheckout();

        $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::uncertain(), FakeWhatsAppGateway::accepted()]);
        $this->runOutbound($gateway);

        // develop's outbound job records an uncertain gateway result (timeout) as failed: never accepted.
        $this->assertCount(1, $gateway->sent, 'Only the summary reached the gateway.');
        $this->assertNotContains($summary->fresh()->status, ['sent', 'delivered', 'read']);
        $this->assertSame('failed', $reply->fresh()->status);
        $this->assertSame('prerequisite_message_not_sent', $reply->fresh()->metadata['failure_reason']);

        // A summary WhatsApp never accepted cannot be confirmed, even if the customer replies yes.
        $this->travel(2)->seconds();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Not placed.')]);
        $this->process($this->inbound(self::PILOT_NUMBER, 'yes'));
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNull($request->fresh()->consumed_by_message_id);
    }

    public function test_queued_kernel_messages_are_not_sent_once_the_pilot_no_longer_covers_the_conversation(): void
    {
        foreach ([
            'pilot disabled' => fn () => Config::set('agent.pilot.enabled', false),
            'tester removed from the allowlist' => fn () => Config::set('agent.pilot.numbers', []),
        ] as $label => $switchOff) {
            $restore = Config::get('agent');
            $this->script([ScriptedLlm::text('Zinger Burger is Rs 550.')]);
            $this->process($this->inbound(self::PILOT_NUMBER, 'zinger price?'));
            $conversation = Conversation::where('remote_jid', self::PILOT_NUMBER.'@s.whatsapp.net')->firstOrFail();
            $reply = collect($this->outbound($conversation))->last();
            $this->assertSame('queued', $reply->status, $label);

            $switchOff();
            $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::accepted()]);
            $this->runOutbound($gateway);

            $this->assertSame([], $gateway->sent, "{$label}: nothing is sent");
            $this->assertSame('failed', $reply->fresh()->status, $label);
            $this->assertSame('suppressed_agent_kernel_inactive', $reply->fresh()->metadata['failure_reason'], $label);
            $this->assertSame('needs_attention', $conversation->fresh()->ai_status, $label);
            Config::set('agent', $restore);
            $conversation->forceFill(['ai_status' => 'idle'])->save();
        }
    }

    public function test_a_whatsapp_menu_request_sends_only_the_flyer_file(): void
    {
        Storage::fake('public');
        $path = 'menu-flyers/'.$this->fixture->business->id.'/menu.jpg';
        Storage::disk('public')->put($path, 'flyer-bytes');
        $flyer = MenuFlyer::create([
            'business_id' => $this->fixture->business->id, 'storage_disk' => 'public', 'original_name' => 'menu.jpg', 'file_path' => $path,
            'file_url' => '', 'file_size' => 11, 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'status' => 'ready',
        ]);
        $this->script([ScriptedLlm::tool('send_menu', []), ScriptedLlm::text('Yeh raha hamara menu!')]);
        $inbound = $this->inbound(self::PILOT_NUMBER, 'menu bhej dein');
        $this->process($inbound);

        $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::accepted()]);
        $this->runOutbound($gateway);

        $this->assertCount(1, $gateway->sent, 'Exactly one outbound send: the flyer.');
        $send = $gateway->sent[0];
        $this->assertSame('', $send['content'], 'No caption, no text menu, no URL in text.');
        $this->assertSame('image', $send['options']['media_type']);
        $this->assertSame('image/jpeg', $send['options']['mime_type']);
        $this->assertStringEndsWith($path, $send['options']['media_url']);
        $this->assertSame(self::PILOT_NUMBER.'@s.whatsapp.net', $send['to']);

        $outbound = $this->outbound($inbound->conversation);
        $this->assertCount(1, $outbound, 'Recorded once in the Inbox.');
        $this->assertSame('image', $outbound[0]->message_type);
        $this->assertSame((string) $flyer->id, $outbound[0]->metadata['flyer_id']);
        $this->assertSame('sent', $outbound[0]->fresh()->status);

        // A worker retry of the same inbound sends nothing more.
        $this->process($inbound);
        $this->runOutbound($gateway);
        $this->assertCount(1, $gateway->sent);
    }

    public function test_a_whatsapp_menu_request_without_a_flyer_sends_only_the_text_menu(): void
    {
        $this->script([ScriptedLlm::tool('send_menu', []), ScriptedLlm::text('Yeh raha hamara menu!')]);
        $this->process($this->inbound(self::PILOT_NUMBER, 'full menu please'));

        $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::accepted()]);
        $this->runOutbound($gateway);

        $this->assertCount(1, $gateway->sent);
        $this->assertStringContainsString('• Zinger Burger — Rs 550', $gateway->sent[0]['content']);
        $this->assertArrayNotHasKey('media_url', $gateway->sent[0]['options']);
        $this->assertStringNotContainsString('Yeh raha hamara menu', $gateway->sent[0]['content']);
    }

    public function test_a_meta_location_pin_reaches_the_kernel_as_validated_coordinates(): void
    {
        $pin = $this->inboundRaw(self::PILOT_NUMBER, ['type' => 'location', 'location' => ['latitude' => 24.92, 'longitude' => 67.09, 'name' => 'Home', 'address' => 'Block 7, Gulshan-e-Iqbal, Karachi', 'url' => 'https://example.test']]);

        $this->assertSame('location', $pin->message_type);
        $this->assertSame(['latitude' => 24.92, 'longitude' => 67.09, 'name' => 'Home', 'address' => 'Block 7, Gulshan-e-Iqbal, Karachi'], $pin->metadata['location']);
        $this->assertSame('📍 Home — Block 7, Gulshan-e-Iqbal, Karachi', $pin->content);

        $this->script([ScriptedLlm::text('Delivery to Gulshan, fee Rs 150.')]);
        $this->process($pin);
        $transaction = AgentTransaction::where('conversation_id', $pin->conversation_id)->sole();
        $this->assertSame(['delivery', 'Block 7, Gulshan-e-Iqbal, Karachi'], [$transaction->fulfillment_type, $transaction->delivery_address]);
    }

    public function test_out_of_range_location_coordinates_are_discarded(): void
    {
        $pin = $this->inboundRaw(self::PILOT_NUMBER, ['type' => 'location', 'location' => ['latitude' => 200, 'longitude' => 67.09, 'address' => 'Gulshan']]);

        $this->assertArrayNotHasKey('location', $pin->metadata ?? []);
    }

    public function test_an_inbound_image_is_mirrored_to_the_durable_disk_at_ingestion(): void
    {
        Storage::fake('s3');
        Config::set('filesystems.default', 's3');
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['url' => 'https://cdn.facebook.com/receipt.jpg', 'mime_type' => 'image/jpeg'], 200),
            'https://cdn.facebook.com/*' => Http::response("\xFF\xD8\xFFreceipt", 200),
        ]);

        $image = $this->inboundRaw(self::PILOT_NUMBER, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]);

        Storage::disk('s3')->assertExists('private/'.$image->metadata['media_path']);
        $this->assertSame("\xFF\xD8\xFFreceipt", Storage::disk('s3')->get('private/'.$image->metadata['media_path']));
        @unlink(storage_path('app/private/'.$image->metadata['media_path']));
    }

    public function test_legacy_outbound_sends_are_unaffected(): void
    {
        // A non-allowlisted customer on the pilot business: the existing bot replies through the same job.
        $legacyInbound = $this->inbound(self::OTHER_NUMBER, 'menu please');
        $this->process($legacyInbound, $this->legacyBot());
        $legacyReply = collect($this->outbound($legacyInbound->conversation))->last();
        $this->assertSame('legacy reply', $legacyReply->content);
        $this->assertSame('queued', $legacyReply->status);

        // Switching the pilot off changes nothing for the existing bot.
        Config::set('agent.pilot.enabled', false);
        $gateway = new FakeWhatsAppGateway([FakeWhatsAppGateway::accepted()]);
        $this->runOutbound($gateway);

        $this->assertSame([$legacyReply->client_message_id], array_column($gateway->sent, 'client_message_id'));
        $this->assertSame('sent', $legacyReply->fresh()->status);
        $this->assertArrayNotHasKey('failure_reason', $legacyReply->fresh()->metadata ?? []);
    }
}
