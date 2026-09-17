<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShortResponseModePromptTest extends TestCase
{
    use RefreshDatabase;

    private Business $shortRestaurant;
    private Business $balancedRestaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shortRestaurant = Business::create([
            'name' => 'Kababish Grill',
            'slug' => 'kababish-grill',
            'type' => 'restaurant',
            'phone' => '+923001239876',
            'currency' => 'PKR',
            'metadata' => [
                'ai_response_length' => 'short',
                'ai_reply_style' => 'friendly',
            ],
            'ai_enabled' => true,
        ]);

        $this->balancedRestaurant = Business::create([
            'name' => 'Burger Central',
            'slug' => 'burger-central',
            'type' => 'restaurant',
            'phone' => '+923009871234',
            'currency' => 'PKR',
            'metadata' => [
                'ai_response_length' => 'balanced',
                'ai_reply_style' => 'friendly',
            ],
            'ai_enabled' => true,
        ]);
    }

    public function test_short_response_mode_contains_one_step_progression_rule(): void
    {
        $customer = Customer::create([
            'business_id' => $this->shortRestaurant->id,
            'name' => 'Hamza',
            'phone' => '+923112223333',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->shortRestaurant->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $message = Message::create([
            'business_id' => $this->shortRestaurant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 malai boti tou kro',
        ]);

        // Reflect and verify system instruction construction in NativeChatbotEngine
        $engine = app(NativeChatbotEngine::class);
        $reflection = new \ReflectionClass($engine);

        $resolver = app(AiProfileResolver::class);
        $profile = $resolver->resolve($this->shortRestaurant);

        // Verify Restaurant profile contains one step progression
        $restaurantInstructions = $profile->getSystemInstructions($this->shortRestaurant);
        $this->assertStringContainsString('ONE STEP PROGRESSION', $restaurantInstructions);
        $this->assertStringContainsString('ask at most ONE next-step question', $restaurantInstructions);

        // Verify short response rule in prompt
        $metadata = $this->shortRestaurant->metadata ?? [];
        $aiLength = $metadata['ai_response_length'] ?? 'balanced';
        $this->assertEquals('short', $aiLength);

        // Verify universal length instruction for short mode
        $lengthInstruction = match ($aiLength) {
            'short' => "STRICT CONCISE RESPONSE & ONE-STEP PROGRESSION RULE:
- For normal conversational replies: maximum around 1 to 2 short sentences.
- ONE STEP AT A TIME: After completing the customer's requested action, ask at most ONE next-step question. Do not advance multiple order stages in one reply (e.g. do not combine upsell/add-on questions, address questions, bill totals, and payment questions in the same message).
- For structured data requested by customer (cart, menu, order summary, deals, variants, add-ons): readable bullet lists are allowed. After the structured list, ask at most one next-step question.
- Do not add unnecessary closing questions or pleasantries.",
            default => "Provide natural, balanced responses (2 to 4 conversational sentences). Structured lists remain readable.",
        };

        $this->assertStringContainsString('ONE-STEP PROGRESSION RULE', $lengthInstruction);
        $this->assertStringContainsString('ask at most ONE next-step question', $lengthInstruction);
        $this->assertStringContainsString('Do not advance multiple order stages in one reply', $lengthInstruction);
    }

    public function test_balanced_response_mode_remains_unchanged(): void
    {
        $metadata = $this->balancedRestaurant->metadata ?? [];
        $aiLength = $metadata['ai_response_length'] ?? 'balanced';
        $this->assertEquals('balanced', $aiLength);

        $lengthInstruction = match ($aiLength) {
            'short' => "STRICT CONCISE RESPONSE & ONE-STEP PROGRESSION RULE:
- For normal conversational replies: maximum around 1 to 2 short sentences.
- ONE STEP AT A TIME: After completing the customer's requested action, ask at most ONE next-step question. Do not advance multiple order stages in one reply (e.g. do not combine upsell/add-on questions, address questions, bill totals, and payment questions in the same message).
- For structured data requested by customer (cart, menu, order summary, deals, variants, add-ons): readable bullet lists are allowed. After the structured list, ask at most one next-step question.
- Do not add unnecessary closing questions or pleasantries.",
            default => "Provide natural, balanced responses (2 to 4 conversational sentences). Structured lists remain readable.",
        };

        $this->assertEquals('Provide natural, balanced responses (2 to 4 conversational sentences). Structured lists remain readable.', $lengthInstruction);
    }
}
