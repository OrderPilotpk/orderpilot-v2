<?php

namespace Tests\Unit\AI;

use App\Domain\Agent\ConversationLanguage;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A customer of a Pakistani restaurant often writes Roman Urdu with English nouns and no English function word
 * ("salam", "qasmabad main house no 34 or cod"). Those used to get an English reply because nothing counted as
 * evidence. A greeting or a longer message with no English marker is now Roman Urdu; a word or two stays English;
 * and a first guess made without evidence is replaced by the first message that does carry evidence.
 */
class CustomerLanguageNeutralTest extends TestCase
{
    use RefreshDatabase;

    private CustomerLanguageResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new CustomerLanguageResolver;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function firstMessages(): array
    {
        return [
            'the greeting from the real chat' => ['salam', 'roman_urdu'],
            'full greeting' => ['Assalam o alaikum', 'roman_urdu'],
            'the address order from the real chat' => ['1kg mix thai chicken qasmabad main house no 34 or cod', 'roman_urdu'],
            'dish names and numbers only' => ['2 zinger 1 fries house 12 latifabad', 'roman_urdu'],
            'one English word' => ['menu', 'english'],
            'one English service word' => ['appointment?', 'english'],
            'hi' => ['hi', 'english'],
            'a short neutral phrase' => ['mix meat price', 'english'],
            'clear English' => ['do you have burgers', 'english'],
            'English order with function words' => ['I want 2 zinger burgers and a coke to house 12', 'english'],
            'clear Roman Urdu' => ['mujhe burger chahiye', 'roman_urdu'],
        ];
    }

    /** @dataProvider firstMessages */
    public function test_the_first_message_gets_the_likely_language(string $text, string $expected): void
    {
        $this->assertSame($expected, $this->resolver->resolve($text), $text);
    }

    public function test_a_business_without_roman_urdu_still_gets_english(): void
    {
        $allowed = ['english' => true, 'romanUrdu' => false, 'urdu' => false, 'sindhi' => false];

        $this->assertSame('english', $this->resolver->resolve('1kg mix thai chicken qasmabad main house no 34 or cod', $allowed));
        $this->assertSame('english', $this->resolver->resolve('salam', $allowed));
    }

    public function test_evidence_is_only_what_belongs_to_one_language(): void
    {
        foreach (['salam', 'mujhe burger chahiye', 'do you have burgers', 'show menu', 'reply in urdu please', 'مینو بھیجیں'] as $text) {
            $this->assertTrue($this->resolver->hasLanguageEvidence($text), $text);
        }
        foreach (['hi', 'menu', '34', 'JazzCash', '1kg mix thai chicken qasmabad main house no 34 or cod', ''] as $text) {
            $this->assertFalse($this->resolver->hasLanguageEvidence($text), "'{$text}'");
        }
    }

    // ---- The conversation keeps its language, and a guess gives way to the first evidence

    private function conversation(?array $languages = null): Conversation
    {
        $business = Business::create(['name' => 'Lang Test', 'slug' => 'lang-'.uniqid(), 'type' => 'restaurant', 'metadata' => $languages !== null ? ['ai_languages' => $languages] : []]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai']);
    }

    private function say(Conversation $conversation, string $text): string
    {
        $message = Message::create([
            'business_id' => $conversation->business_id, 'conversation_id' => $conversation->id, 'client_message_id' => (string) Str::uuid(),
            'direction' => 'inbound', 'sender_type' => 'customer', 'message_type' => 'text', 'content' => $text, 'status' => 'delivered',
        ]);

        return app(ConversationLanguage::class)->forTurn($conversation->fresh(), $message);
    }

    public function test_the_real_chat_now_stays_in_roman_urdu(): void
    {
        $conversation = $this->conversation();

        $this->assertSame('roman_urdu', $this->say($conversation, 'salam'));
        $this->assertSame('roman_urdu', $this->say($conversation, '1kg mix thai chicken qasmabad main house no 34 or cod'));
        $this->assertSame('roman_urdu', $this->say($conversation, 'yes mix mea'));
        $this->assertSame('roman_urdu', $this->say($conversation, 'yes'));
    }

    public function test_a_guess_without_evidence_is_replaced_at_once_by_the_first_clear_message(): void
    {
        $conversation = $this->conversation();

        $this->assertSame('english', $this->say($conversation, 'menu'));
        $this->assertTrue(ConversationLanguage::storedFor($conversation->fresh()) === 'english');
        $this->assertTrue($conversation->fresh()->metadata[ConversationLanguage::METADATA_KEY]['provisional']);

        // Two words are normally too few to switch a conversation, but the earlier language was only a guess.
        $this->assertSame('roman_urdu', $this->say($conversation, 'kya price'));
        $this->assertFalse($conversation->fresh()->metadata[ConversationLanguage::METADATA_KEY]['provisional']);
    }

    public function test_a_language_that_rested_on_evidence_is_not_flipped_by_a_short_message(): void
    {
        $conversation = $this->conversation();

        $this->assertSame('english', $this->say($conversation, 'do you have burgers'));
        $this->assertSame('english', $this->say($conversation, 'kya hai'), 'two words do not switch a language the customer clearly used');
        $this->assertSame('roman_urdu', $this->say($conversation, 'mujhe zinger burger chahiye'), 'a real sentence does');
    }

    public function test_the_flag_is_kept_while_nothing_says_anything(): void
    {
        $conversation = $this->conversation();

        $this->say($conversation, 'hi');
        $this->say($conversation, '34');
        $this->assertTrue($conversation->fresh()->metadata[ConversationLanguage::METADATA_KEY]['provisional']);
    }

    public function test_an_explicit_request_still_wins_and_a_disabled_language_is_never_used(): void
    {
        $conversation = $this->conversation(['english' => true, 'romanUrdu' => false, 'urdu' => false, 'sindhi' => false]);

        $this->assertSame('english', $this->say($conversation, 'salam'));
        $this->assertSame('english', $this->say($conversation, 'mujhe zinger burger chahiye'));
    }
}
