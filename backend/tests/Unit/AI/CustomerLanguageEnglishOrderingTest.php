<?php

namespace Tests\Unit\AI;

use App\Domain\Agent\ConversationLanguage;
use App\Domain\AI\Services\CustomerLanguageResolver;
use Tests\TestCase;

/**
 * Pakistani dish names are used in English sentences too. An English customer ordering "2 chicken
 * biryani" must keep getting English; real Roman Urdu must still be recognised.
 */
class CustomerLanguageEnglishOrderingTest extends TestCase
{
    private CustomerLanguageResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new CustomerLanguageResolver;
    }

    /** @return array<string, array{0: string}> */
    public static function englishOrders(): array
    {
        return array_map(fn ($t) => [$t], [
            'add 2 biryani and a naan' => 'add 2 biryani and a naan',
            'I want 2 chicken biryani please' => 'I want 2 chicken biryani please',
            'can I order a karahi' => 'can I order a karahi',
            'two chicken boti and one roti please' => 'two chicken boti and one roti please',
            'how much is the mutton karahi' => 'how much is the mutton karahi',
            'give me a zinger burger and a coke' => 'give me a zinger burger and a coke',
            'do you deliver to DHA' => 'do you deliver to DHA',
            'I need the main course menu' => 'I need the main course menu',
            'what is the price per plate' => 'what is the price per plate',
            'send me the menu' => 'send me the menu',
            'bot reply: added to your order' => "I've added 1 Chicken Biryani (Rs. 450) to your order.",
            'pickup and cash please' => "that's all, pickup and cash",
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function romanUrduOrders(): array
    {
        return array_map(fn ($t) => [$t], [
            'bhai 2 biryani chahiye' => 'bhai 2 biryani chahiye',
            'mujhe zinger burger chahiye' => 'mujhe zinger burger chahiye',
            '2 karahi aur ek naan de dein' => '2 karahi aur ek naan de dein',
            'aap ka delivery charge kitna hai' => 'aap ka delivery charge kitna hai',
            'menu bhejo' => 'menu bhejo',
            'delivery hoti hai kya' => 'delivery hoti hai kya',
            'order kar dein' => 'order kar dein',
            'g confirm kr dain' => 'g confirm kr dain',
            'theek hai pickup karunga' => 'theek hai pickup karunga',
            'mutton karahi milegi aaj?' => 'mutton karahi milegi aaj?',
            'kal subah delivery hogi?' => 'kal subah delivery hogi?',
            'kya yeh dish aaj mil jaye gi?' => 'kya yeh dish aaj mil jaye gi?',
            'burger mein kaun kaun si variety hai?' => 'burger mein kaun kaun si variety hai?',
            'biryani sirf itna lagega?' => 'biryani sirf itna lagega?',
        ]);
    }

    /**
     * @dataProvider englishOrders
     */
    public function test_english_orders_are_english_with_or_without_context(string $text): void
    {
        $this->assertSame('english', $this->resolver->resolve($text), $text);
        $this->assertSame('english', $this->resolver->resolve($text, null, 'roman_urdu'), "{$text} (in a Roman Urdu chat)");
    }

    /**
     * @dataProvider romanUrduOrders
     */
    public function test_roman_urdu_is_still_recognised(string $text): void
    {
        $this->assertSame('roman_urdu', $this->resolver->resolve($text), $text);
        $this->assertSame('roman_urdu', $this->resolver->resolve($text, null, 'english'), "{$text} (in an English chat)");
    }

    public function test_dish_names_alone_say_nothing_and_follow_the_conversation(): void
    {
        foreach (['biryani', '2 zinger burger', 'karahi naan roti'] as $text) {
            $this->assertSame('english', $this->resolver->resolve($text), $text);
            $this->assertSame('english', $this->resolver->resolve($text, null, 'english'), $text);
            $this->assertSame('roman_urdu', $this->resolver->resolve($text, null, 'roman_urdu'), $text);
        }
    }

    public function test_a_tie_stays_in_the_current_language_and_defaults_to_roman_urdu_without_context(): void
    {
        $this->assertSame('english', $this->resolver->resolve('thanks bhai', null, 'english'));
        $this->assertSame('roman_urdu', $this->resolver->resolve('thanks bhai', null, 'roman_urdu'));
        $this->assertSame('roman_urdu', $this->resolver->resolve('thanks bhai'), 'Unchanged default when nothing is known.');
    }

    public function test_the_kernel_does_not_flip_an_english_chat_to_roman_urdu_on_a_dish_name(): void
    {
        $language = new ConversationLanguage($this->resolver);

        $this->assertSame('english', $language->decide('add 2 biryani and a naan', null, 'english'));
        $this->assertSame('english', $language->decide('I want 2 chicken biryani please', null, null));
    }

    public function test_the_kernel_still_switches_a_chat_that_really_changes_language(): void
    {
        $language = new ConversationLanguage($this->resolver);

        $this->assertSame('roman_urdu', $language->decide('bhai 2 biryani chahiye abhi', null, 'english'));
    }
}
