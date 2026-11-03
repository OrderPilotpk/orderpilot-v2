<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\ConversationLanguage;
use App\Domain\Agent\CustomerNotices;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Jobs\ProcessConversationMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FixedConsentClassifier;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Customer-facing quality of kernel conversations: one consistent reply language
 * (model and system-written replies), the dashboard tone and length settings,
 * authoritative payment methods, and receipts sent before an order is placed.
 */
class ConversationQualityTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00receipt-image-bytes";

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

    private function process(Message $inbound): ?Message
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);

        return Message::where('conversation_id', $this->fixture->conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->where(fn ($q) => $q->whereNull('metadata->is_checkout_summary')->orWhere('metadata->is_checkout_summary', false))
            ->latest('created_at')->first();
    }

    private function text(string $text): Message
    {
        $this->travel(2)->seconds();

        return app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
    }

    private function say(string $text, string $reply = 'ok'): ScriptedLlm
    {
        $llm = $this->script([ScriptedLlm::text($reply)]);
        $this->process($this->text($text));

        return $llm;
    }

    private function media(array $extra = [], string $type = 'image'): Message
    {
        $message = $this->text('📷 [Image Attachment]');
        $relative = 'whatsapp_media/'.$this->fixture->business->id.'/'.Str::random(10).'.jpg';
        $absolute = storage_path('app/private/'.$relative);
        @mkdir(dirname($absolute), 0755, true);
        file_put_contents($absolute, self::JPEG);
        $this->files[] = $absolute;
        $message->forceFill(['message_type' => $type, 'metadata' => array_merge($message->metadata ?? [], ['media_path' => $relative, 'media_type' => $type], $extra)])->save();

        return $message->fresh();
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    private function setBusiness(array $metadata): void
    {
        $business = $this->fixture->business;
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], $metadata)])->save();
    }

    private function placeJazzCashOrder(string $text = '1 coke pickup jazzcash', string $method = 'jazzcash'): RestaurantOrder
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => $method]],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Place it?'),
        ]);
        $this->process($this->text($text));
        $request = AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->firstOrFail();
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => (string) $request->id]), ScriptedLlm::text('Placed.')]);
        $this->process($this->text('haan'));

        return RestaurantOrder::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->firstOrFail();
    }

    // ---- FIX 1: language

    public function test_roman_urdu_is_kept_across_short_and_neutral_turns(): void
    {
        $this->assertStringContainsString('Reply in Roman Urdu', $this->say('2 zinger burger chahiye bhai')->requests[0]['system']);

        foreach (['ok', '2', 'JazzCash', 'pickup'] as $neutral) {
            $system = $this->say($neutral)->requests[0]['system'];
            $this->assertStringContainsString('Reply in Roman Urdu', $system, "'{$neutral}' keeps the conversation's language.");
        }
    }

    public function test_an_explicit_request_or_a_clear_english_message_switches_language(): void
    {
        $this->say('mujhe menu dikha dein');
        $this->assertStringContainsString('Reply in English.', $this->say('please reply in English')->requests[0]['system']);

        $this->say('acha theek hai bhai, kya rate hai');
        $this->assertStringContainsString('Reply in Roman Urdu', $this->say('ok')->requests[0]['system']);
        $this->assertStringContainsString('Reply in English.', $this->say('What are your opening hours today?')->requests[0]['system']);
    }

    public function test_the_business_language_settings_are_honoured(): void
    {
        $this->setBusiness(['ai_languages' => ['english' => true, 'romanUrdu' => false, 'urdu' => false, 'sindhi' => false]]);

        $system = $this->say('2 zinger burger chahiye bhai')->requests[0]['system'];

        $this->assertStringContainsString('Reply in English.', $system);
        $this->assertStringContainsString('The business supports: English.', $system);
    }

    public function test_language_decisions_follow_the_canonical_resolver(): void
    {
        $languages = app(ConversationLanguage::class);
        $all = null;

        $this->assertSame(CustomerLanguageResolver::LANG_ROMAN_URDU, $languages->decide('thanks', $all, CustomerLanguageResolver::LANG_ROMAN_URDU), 'One English word does not switch.');
        $this->assertSame(CustomerLanguageResolver::LANG_ENGLISH, $languages->decide('thank you so much for the help', $all, CustomerLanguageResolver::LANG_ROMAN_URDU));
        $this->assertSame(CustomerLanguageResolver::LANG_ROMAN_URDU, $languages->decide('', $all, CustomerLanguageResolver::LANG_ROMAN_URDU), 'Media keeps the language.');
        $this->assertSame(CustomerLanguageResolver::LANG_ROMAN_URDU, $languages->decide('roman urdu mein jawab do', $all, CustomerLanguageResolver::LANG_ENGLISH));
    }

    public function test_a_voice_note_gets_the_owners_own_message_when_one_is_set(): void
    {
        $this->say('2 zinger burger chahiye bhai');
        $this->fixture->business->update(['metadata' => array_merge($this->fixture->business->metadata ?? [], ['voice_note_message' => 'Hum voice note nahi sun sakte, likh kar bhej dein. Shukriya!'])]);

        $voice = $this->media(['media_type' => 'audio', 'voice_file_path' => '/tmp/voice.ogg'], 'audio');
        $this->assertSame('Hum voice note nahi sun sakte, likh kar bhej dein. Shukriya!', $this->process($voice)->content);

        $this->fixture->business->update(['metadata' => array_merge($this->fixture->business->metadata ?? [], ['voice_note_message' => null])]);
        $voice2 = $this->media(['media_type' => 'audio', 'voice_file_path' => '/tmp/voice2.ogg'], 'audio');
        $this->assertSame(CustomerNotices::text('voice_unsupported', CustomerLanguageResolver::LANG_ROMAN_URDU), $this->process($voice2)->content, 'Without an owner message the built-in text is used.');
    }

    public function test_system_written_replies_follow_the_customers_language_and_are_never_bilingual(): void
    {
        $this->say('2 zinger burger chahiye bhai');

        $voice = $this->media(['media_type' => 'audio', 'voice_file_path' => '/tmp/voice.ogg'], 'audio');
        $this->assertSame(CustomerNotices::text('voice_unsupported', CustomerLanguageResolver::LANG_ROMAN_URDU), $this->process($voice)->content);

        $this->script([new \RuntimeException('Bedrock API request failed: throttled')]);
        $this->assertSame(CustomerNotices::text('error', CustomerLanguageResolver::LANG_ROMAN_URDU), $this->process($this->text('acha kitne ka hai'))->content);

        $this->script([ScriptedLlm::text('unused')]);
        $this->assertSame(CustomerNotices::text('reset', CustomerLanguageResolver::LANG_ROMAN_URDU), $this->process($this->text('reset'))->content);

        foreach (['voice_unsupported', 'reset', 'error', 'receipt_attached', 'receipt_order_not_placed', 'receipt_no_order'] as $key) {
            $ru = CustomerNotices::text($key, CustomerLanguageResolver::LANG_ROMAN_URDU, ['order' => 'OP-0001']);
            $this->assertStringNotContainsString("\n", $ru, "{$key} is one message, not two paragraphs.");
            $this->assertDoesNotMatchRegularExpression('/\b(Sorry|Thank you|Please|We )\b/', $ru, "{$key} has no English copy.");
            $this->assertStringNotContainsString('Shukriya', CustomerNotices::text($key, CustomerLanguageResolver::LANG_ENGLISH, ['order' => 'OP-0001']));
        }
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', CustomerNotices::text('reset', CustomerLanguageResolver::LANG_URDU));
    }

    // ---- FIX 2: dashboard tone and length

    public function test_every_tone_and_length_setting_reaches_the_kernel(): void
    {
        $expected = ['professional' => 'professional and courteous', 'friendly' => 'friendly and warm', 'casual' => 'casual and relaxed', 'enthusiastic' => 'enthusiastic and upbeat'];
        foreach ($expected as $style => $phrase) {
            foreach (['short' => 'one clear sentence, two only when needed', 'balanced' => 'still normally one or two sentences'] as $length => $lengthPhrase) {
                $this->setBusiness(['ai_reply_style' => $style, 'ai_response_length' => $length]);
                $system = $this->say('menu?')->requests[0]['system'];

                $this->assertStringContainsString("- Tone: {$phrase}", $system);
                $this->assertStringContainsString("- Length: {$length}: {$lengthPhrase}", $system);
                $this->assertStringContainsString('Length never cuts essential information', $system);
                $this->assertStringContainsString('For every tone and length: answer what the customer asked directly', $system);
                $this->assertStringNotContainsString('two to four sentences', $system, 'No setting asks for long routine replies.');
            }
        }
    }

    public function test_missing_settings_default_to_friendly_and_balanced(): void
    {
        $metadata = $this->fixture->business->metadata;
        unset($metadata['ai_reply_style'], $metadata['ai_response_length']);
        $this->fixture->business->forceFill(['metadata' => $metadata])->save();

        $system = $this->say('menu?')->requests[0]['system'];

        $this->assertStringContainsString('- Tone: friendly and warm', $system);
        $this->assertStringContainsString('- Length: balanced', $system);
    }

    // ---- FIX 3: authoritative payment methods and relevant replies

    public function test_accepted_payment_methods_come_from_the_payment_settings(): void
    {
        $this->assertStringContainsString('- Accepted payment methods: Cash on Delivery (COD), JazzCash', $this->say('jazzcash chalta hai?')->requests[0]['system']);

        $settings = $this->fixture->business->metadata['payment_settings'];
        $settings['jazzcash']['enabled'] = false;
        $this->setBusiness(['payment_settings' => $settings]);
        $system = $this->say('jazzcash chalta hai?')->requests[0]['system'];

        $this->assertStringContainsString('- Accepted payment methods: Cash on Delivery (COD)', $system);
        $this->assertStringNotContainsString('COD), JazzCash', $system);
    }

    public function test_a_payment_method_name_or_alias_resolves_to_its_enabled_method(): void
    {
        foreach (['JazzCash' => 'jazzcash', 'Jazz Cash' => 'jazzcash', 'cash' => 'cod', 'Cash on Delivery (COD)' => 'cod'] as $given => $code) {
            $llm = $this->script([ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
                ['set_order_details', ['payment_method' => $given]],
            ]), ScriptedLlm::text('ok')]);
            $this->process($this->text("1 coke, {$given}"));

            $this->assertSame('ok', $llm->lastToolResults(1)[1]['status'], "'{$given}' is accepted.");
            $this->assertSame($code, AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->where('active_key', AgentTransaction::ACTIVE)->value('payment_method'));
        }
    }

    public function test_a_disabled_payment_method_is_rejected_with_the_accepted_ones(): void
    {
        $llm = $this->script([ScriptedLlm::tools([
            ['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]],
            ['set_order_details', ['payment_method' => 'EasyPaisa']],
        ]), ScriptedLlm::text('ok')]);
        $this->process($this->text('1 coke, easypaisa'));

        $result = $llm->lastToolResults(1)[1];
        $this->assertSame('PAYMENT_METHOD_UNAVAILABLE', $result['data']['code']);
        $this->assertStringContainsString('not enabled for this restaurant. Accepted: Cash on Delivery (COD), JazzCash.', $result['data']['message'] ?? json_encode($result));
        $this->assertNull(AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->value('payment_method'));
    }

    public function test_guidance_asks_for_checkout_details_only_when_the_customer_is_done(): void
    {
        $system = $this->say('menu?')->requests[0]['system'];

        $this->assertStringContainsString('do not ask about delivery, pickup or payment', $system);
        $this->assertStringContainsString('when the customer says they are done or wants to place the order, ask only for what is still missing', $system);
        $this->assertStringContainsString('answer what the customer asked directly, add one essential clarification only if needed, then stop', $system);
        $this->assertStringContainsString('Do not add: greetings mid-conversation, recaps of the order', $system);
        $this->assertStringContainsString('give the order number and what its status means in plain words, once (not the raw status label plus an explanation). The result has no delivery time', $system);
    }

    // ---- Payment settings: account details, the owner's instructions and the receipt toggle

    /** The confirm_order result the model received when the order was placed. */
    private function placedFacts(string $method = 'jazzcash'): array
    {
        $order = $this->placeJazzCashOrder("1 coke pickup {$method}", $method);
        $facts = app(AiLlmClient::class)->toolResults(1)[0]['data'];
        $this->assertSame($order->order_number, $facts['order_number']);

        return $facts;
    }

    /** @param  bool|null  $legacyReceiptRequired  the removed dashboard toggle, as still stored by older businesses */
    private function paymentSettings(string $instructions, ?bool $legacyReceiptRequired = null): void
    {
        $settings = array_merge($this->fixture->business->metadata['payment_settings'], ['instructions' => $instructions]);
        if ($legacyReceiptRequired !== null) {
            $settings['receipt_required'] = $legacyReceiptRequired;
        }
        $this->setBusiness(['payment_settings' => $settings]);
    }

    public function test_digital_order_gets_account_details_the_restaurants_instructions_and_a_receipt_requirement(): void
    {
        $this->paymentSettings('Transfer ke baad screenshot isi chat mein bhej dein.');

        $facts = $this->placedFacts();

        $this->assertSame('awaiting_receipt', RestaurantOrder::sole()->payment_status);
        $this->assertSame('Account Title: Karachi Grill House, Account Number: 03000000000', $facts['payment_instructions']);
        $this->assertSame('Transfer ke baad screenshot isi chat mein bhej dein.', $facts['restaurant_payment_note']);
        $this->assertTrue($facts['receipt_required']);
    }

    public function test_a_stale_receipt_setting_turned_off_cannot_skip_the_receipt(): void
    {
        $this->paymentSettings('Please add your order number as the transfer reference.', legacyReceiptRequired: false);

        $facts = $this->placedFacts();
        $order = RestaurantOrder::sole();

        $this->assertSame('awaiting_receipt', $order->payment_status, 'Digital payments always await a receipt.');
        $this->assertSame('Account Title: Karachi Grill House, Account Number: 03000000000', $facts['payment_instructions']);
        $this->assertSame('Please add your order number as the transfer reference.', $facts['restaurant_payment_note']);
        $this->assertTrue($facts['receipt_required']);

        // The receipt moves the order to verification, never to paid.
        $this->process($this->media());
        $this->assertSame('verification_pending', $order->fresh()->payment_status);
    }

    public function test_cash_on_delivery_gets_no_account_details_instructions_or_receipt_request(): void
    {
        $this->paymentSettings('JazzCash 03000000000 par bhej kar screenshot dein.');

        $facts = $this->placedFacts('cod');

        $this->assertSame('pending', RestaurantOrder::sole()->payment_status);
        $this->assertArrayNotHasKey('payment_instructions', $facts);
        $this->assertArrayNotHasKey('restaurant_payment_note', $facts);
        $this->assertFalse($facts['receipt_required']);
        $this->assertStringNotContainsString('03000000000', json_encode($facts));
    }

    public function test_blank_instructions_add_no_payment_note(): void
    {
        $this->paymentSettings("  \n ");

        $this->assertArrayNotHasKey('restaurant_payment_note', $this->placedFacts());
    }

    public function test_guidance_requests_a_receipt_for_digital_payments_whatever_the_note_says(): void
    {
        $system = $this->say('menu?')->requests[0]['system'];

        $this->assertStringContainsString('Follow receipt_status, whatever the note says: "required" means ask the customer to send the payment receipt or screenshot here after paying; "resubmit" means ask for a clear replacement; "submitted" means the receipt is already being verified; "verified" means the payment is already confirmed; for any other value never ask for a receipt. Never ask for a receipt before the order is placed.', $system);
        $this->assertStringNotContainsString('payment_settings', $system);
    }

    // ---- FIX 4: receipts before an order is placed

    public function test_a_receipt_sent_before_the_order_is_placed_is_not_reported_as_attached(): void
    {
        $this->script([ScriptedLlm::tools([['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 1]]]]]), ScriptedLlm::text('Added.')]);
        $this->process($this->text('1 coke chahiye, jazzcash se payment karunga'));

        $reply = $this->process($this->media());

        $this->assertSame(CustomerNotices::text('receipt_order_not_placed', CustomerLanguageResolver::LANG_ROMAN_URDU), $reply->content);
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNotSame('needs_attention', $this->fixture->conversation->fresh()->ai_status, 'The customer was told what to do.');
    }

    public function test_a_receipt_during_a_new_order_is_never_silently_attached_to_an_older_one(): void
    {
        $older = $this->placeJazzCashOrder();
        $this->script([ScriptedLlm::tools([['add_to_order', ['lines' => [['item_id' => $this->item('Coke'), 'quantity' => 2]]]]]), ScriptedLlm::text('Added.')]);
        $this->process($this->text('2 more coke please'));

        $reply = $this->process($this->media());

        $this->assertSame(CustomerNotices::text('receipt_choose_order_draft', CustomerLanguageResolver::LANG_ENGLISH, ['orders' => $older->order_number]), $reply->content);
        $this->assertSame('awaiting_receipt', $older->fresh()->payment_status, 'Nothing attached until the customer names the order.');

        $this->script([ScriptedLlm::text('unused')]);
        $named = $this->process($this->text("it is for {$older->order_number}"));
        $this->assertSame('verification_pending', $older->fresh()->payment_status);
        $this->files[] = storage_path('app/'.$older->fresh()->payment_receipt_path);
        $this->assertSame(CustomerNotices::text('receipt_attached', CustomerLanguageResolver::LANG_ENGLISH, ['order' => $older->order_number]), $named->content);
    }

    public function test_a_repeat_receipt_names_the_order_already_being_verified(): void
    {
        $order = $this->placeJazzCashOrder();
        $this->process($this->media());
        $this->files[] = storage_path('app/'.$order->fresh()->payment_receipt_path);

        $again = $this->process($this->media());

        $this->assertSame(CustomerNotices::text('receipt_already_submitted', CustomerLanguageResolver::LANG_ENGLISH, ['order' => $order->order_number]), $again->content);
    }

    public function test_an_unsupported_message_type_gets_an_honest_reply(): void
    {
        $this->say('2 zinger burger chahiye bhai');
        $video = $this->text('');
        $video->forceFill(['message_type' => 'video', 'content' => ''])->save();

        $this->script([ScriptedLlm::text('unused')]);

        $this->assertSame(CustomerNotices::text('unsupported_message', CustomerLanguageResolver::LANG_ROMAN_URDU), $this->process($video->fresh())->content);
    }
}
