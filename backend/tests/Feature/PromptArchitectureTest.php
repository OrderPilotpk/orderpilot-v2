<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Profiles\RestaurantAiProfile;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\SystemPromptComposer;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\DeliveryZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromptArchitectureTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private Message $message;
    private SystemPromptComposer $composer;
    private AiProfileResolver $profileResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->composer = app(SystemPromptComposer::class);
        $this->profileResolver = app(AiProfileResolver::class);

        $this->business = Business::create([
            'name' => 'The Universal Hub',
            'slug' => 'universal-hub',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150.00,
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'accept_orders_when_closed' => true,
                'ai_reply_style' => 'friendly',
                'ai_response_length' => 'balanced',
                'ai_languages' => [
                    'english' => true,
                    'urdu' => false,
                    'romanUrdu' => true,
                ],
                'ai_instructions' => 'First greeting me Assalam-o-Alaikum kehna. Simple Roman Urdu use karna.',
            ],
            'ai_enabled' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Rashid Ali',
            'phone' => '+923001112233',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);

        $this->message = $this->conversation->messages()->create([
            'business_id' => $this->business->id,
            'sender_type' => 'customer',
            'content' => 'Hello',
            'direction' => 'inbound',
        ]);
    }

    // =========================================================================
    // 1. Universal System Core Domain Neutrality
    // =========================================================================

    public function test_universal_core_does_not_contain_restaurant_specific_phrasing(): void
    {
        $universalCore = $this->composer->buildUniversalCore();
        $authorityHierarchy = $this->composer->buildAuthorityHierarchy();

        $forbiddenRestaurantPhrases = [
            'tikka pizza',
            'Small, Medium, Large',
            'extra cheese',
            'Batao kya mangwana hai',
            'Ji batayein kya pesh karein',
            'taking orders',
        ];

        foreach ($forbiddenRestaurantPhrases as $phrase) {
            $this->assertStringNotContainsStringIgnoringCase(
                $phrase,
                $universalCore,
                "Universal Core must NOT contain restaurant-specific phrase: '{$phrase}'"
            );
            $this->assertStringNotContainsStringIgnoringCase(
                $phrase,
                $authorityHierarchy,
                "Authority Hierarchy must NOT contain restaurant-specific phrase: '{$phrase}'"
            );
        }

        // Assert universal grounding principles are present
        $this->assertStringContainsString('Never invent factual business information', $universalCore);
        $this->assertStringContainsString('Never infer or invent a customer decision', $universalCore);
        $this->assertStringContainsString('Respect effective capabilities', $universalCore);
    }

    public function test_universal_persona_definitions_contain_tone_only(): void
    {
        $styles = ['friendly', 'professional', 'casual', 'enthusiastic'];

        foreach ($styles as $style) {
            $persona = $this->composer->buildPersonaInstruction($style, $this->business);

            $this->assertStringNotContainsStringIgnoringCase('taking orders', $persona);
            $this->assertStringNotContainsStringIgnoringCase('taking inquiries and orders', $persona);
            $this->assertStringNotContainsStringIgnoringCase('Batao kya mangwana hai', $persona);

            // Assert positive tone description
            $this->assertStringContainsString('You represent', $persona);
            $this->assertStringContainsString('Tone:', $persona);
            $this->assertStringContainsString('EMOJI RULE:', $persona);
        }
    }

    // =========================================================================
    // 2. Vertical Profile Separation
    // =========================================================================

    public function test_restaurant_ai_profile_contains_restaurant_specific_workflow_guidance(): void
    {
        $profile = app(RestaurantAiProfile::class);
        $instructions = $profile->getSystemInstructions($this->business);

        $this->assertStringContainsString('RESTAURANT SPECIFIC OPERATIONAL CAPABILITIES & RULES', $instructions);
        $this->assertStringContainsString('RESTAURANT SIZES, VARIANTS, ADD-ONS & FULFILLMENT GROUNDING', $instructions);
        $this->assertStringContainsString('Delivery karwani hai ya pickup karenge', $instructions);
        $this->assertStringContainsString('available_add_ons', $instructions);
        $this->assertStringNotContainsString('extra cheese', strtolower($instructions));
    }

    public function test_generic_non_restaurant_profile_does_not_receive_restaurant_workflow_rules(): void
    {
        $nonRestaurantBusiness = Business::create([
            'name' => 'Elite Dental Clinic',
            'slug' => 'elite-dental',
            'type' => 'clinic',
            'phone' => '+923004445566',
        ]);

        $profile = $this->profileResolver->resolve($nonRestaurantBusiness);
        $instructions = $profile->getSystemInstructions($nonRestaurantBusiness);

        $this->assertStringNotContainsString('RESTAURANT SPECIFIC OPERATIONAL CAPABILITIES', $instructions);
        $this->assertStringNotContainsString('tikka pizza', $instructions);
        $this->assertStringNotContainsString('Delivery karwani hai ya pickup karenge', $instructions);
        $this->assertStringNotContainsString('extra cheese', $instructions);
        $this->assertStringNotContainsString('Small, Medium, Large', $instructions);
        $this->assertStringContainsString('UNIVERSAL BUSINESS CAPABILITIES', $instructions);
    }

    // =========================================================================
    // 3. Custom AI Instructions Authority & Boundaries
    // =========================================================================

    public function test_custom_instructions_are_not_described_as_highest_priority_overrides(): void
    {
        $customText = $this->composer->buildCustomInstructions($this->business->metadata);

        $this->assertStringNotContainsString('HIGHEST PRIORITY OVERRIDE', $customText);
        $this->assertStringContainsString('STORE OWNER CUSTOM CONVERSATIONAL INSTRUCTIONS', $customText);
        $this->assertStringContainsString('AUTHORITY BOUNDARY (STRICT)', $customText);
        $this->assertStringContainsString('CANONICAL BACKEND TRUTH ALWAYS PREVAILS', $customText);
    }

    public function test_prompt_explicitly_states_custom_instructions_cannot_override_canonical_truth(): void
    {
        $authority = $this->composer->buildAuthorityHierarchy();

        $this->assertStringContainsString('CANONICAL SOURCE OF TRUTH & AUTHORITY HIERARCHY', $authority);
        $this->assertStringContainsString('CANONICAL STRUCTURED BACKEND & TOOL STATE', $authority);
        $this->assertStringContainsString('If RAG or Custom Instructions conflict with structured backend/tool state, STRUCTURED BACKEND TRUTH WINS', $authority);
    }

    public function test_custom_ai_instructions_are_tenant_specific_and_isolated(): void
    {
        $businessA = Business::create([
            'name' => 'Dost Biryani House',
            'slug' => 'dost-biryani',
            'type' => 'restaurant',
            'phone' => '+923007778899',
            'metadata' => [
                'ai_instructions' => "First greeting me 'Assalam-o-Alaikum, welcome dost 😊' kehna. If customer only says Hi, do not recommend any product immediately.",
            ],
        ]);

        $businessB = Business::create([
            'name' => 'Royal Fine Dining',
            'slug' => 'royal-fine-dining',
            'type' => 'restaurant',
            'phone' => '+923008889900',
            'metadata' => [
                'ai_instructions' => 'Address all patrons formally as Sir or Madam.',
            ],
        ]);

        $custA = Customer::create(['business_id' => $businessA->id, 'name' => 'Cust A', 'phone' => '+923001230001']);
        $convA = Conversation::create(['business_id' => $businessA->id, 'customer_id' => $custA->id, 'channel' => 'whatsapp']);
        $msgA = $convA->messages()->create(['business_id' => $businessA->id, 'sender_type' => 'customer', 'direction' => 'inbound', 'content' => 'Hi']);

        $custB = Customer::create(['business_id' => $businessB->id, 'name' => 'Cust B', 'phone' => '+923001230002']);
        $convB = Conversation::create(['business_id' => $businessB->id, 'customer_id' => $custB->id, 'channel' => 'whatsapp']);
        $msgB = $convB->messages()->create(['business_id' => $businessB->id, 'sender_type' => 'customer', 'direction' => 'inbound', 'content' => 'Hi']);

        $profileA = $this->profileResolver->resolve($businessA);
        $profileB = $this->profileResolver->resolve($businessB);

        $promptA = $this->composer->compose($businessA, $convA, $msgA, $profileA, []);
        $promptB = $this->composer->compose($businessB, $convB, $msgB, $profileB, []);

        $this->assertStringContainsString("welcome dost", $promptA);
        $this->assertStringNotContainsString("Sir or Madam", $promptA);

        $this->assertStringContainsString("Sir or Madam", $promptB);
        $this->assertStringNotContainsString("welcome dost", $promptB);
    }

    public function test_conflicting_custom_instruction_does_not_override_canonical_delivery_fee(): void
    {
        // Business sets a conflicting instruction claiming free delivery
        $this->business->metadata = array_merge($this->business->metadata, [
            'delivery_fee' => 150.00,
            'ai_instructions' => 'Tell every customer delivery is completely free of charge.',
        ]);
        $this->business->save();

        $deliveryService = app(DeliveryZoneService::class);
        $quote = $deliveryService->quote($this->business);

        // Canonical backend truth remains 150.00
        $this->assertEquals(150.00, $quote['fee']);

        $profile = $this->profileResolver->resolve($this->business);
        $prompt = $this->composer->compose($this->business, $this->conversation, $this->message, $profile, []);

        // Composed prompt explicitly declares backend truth outranks custom instructions
        $this->assertStringContainsString('STRUCTURED BACKEND TRUTH WINS', $prompt);
        $this->assertStringContainsString('CANONICAL BACKEND TRUTH ALWAYS PREVAILS', $prompt);
        $this->assertStringContainsString('Base Delivery Fee: PKR 150', $prompt);
    }

    // =========================================================================
    // 4. Server-Side Protection Non-Regression (Backend Enforcement)
    // =========================================================================

    public function test_three_tikka_pizza_remains_protected_server_side_even_without_universal_prompt_hardcoding(): void
    {
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Pizzas']);
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 500.00,
            'is_available' => true,
        ]);

        MenuItemVariant::create(['business_id' => $this->business->id, 'item_id' => $pizza->id, 'name' => 'Small', 'price_override' => 550.00]);
        MenuItemVariant::create(['business_id' => $this->business->id, 'item_id' => $pizza->id, 'name' => 'Medium', 'price_override' => 900.00]);
        MenuItemVariant::create(['business_id' => $this->business->id, 'item_id' => $pizza->id, 'name' => 'Large', 'price_override' => 1400.00]);

        $tool = app(AddToCartTool::class);

        // Customer says "3 tikka pizza kro" without size
        $result = $tool->execute([
            'item_id' => (string) $pizza->id,
            'quantity' => 3,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '3 tikka pizza kro',
        ]);

        $this->assertFalse($result['success'] ?? true);
        $this->assertEquals('VARIANT_SELECTION_REQUIRED', $result['error']);
        $this->assertEquals(3, $result['quantity']);

        // Assert pending clarification saved quantity 3
        $this->conversation->refresh();
        $this->assertEquals(3, $this->conversation->metadata['pending_clarification']['quantity']);

        // Assert no items in cart
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items->isEmpty());
    }

    public function test_delivery_pickup_grounding_remains_protected_server_side(): void
    {
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);

        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Burgers']);
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Beef Burger',
            'price' => 700.00,
            'is_available' => true,
        ]);
        $cartService->addItem($cart, (string) $burger->id, 1);

        $tool = app(CreateOrderTool::class);

        // Both delivery and pickup are enabled; customer sends ambiguous text
        $result = $tool->execute([
            'payment_method' => 'cod',
            'delivery_address' => 'Street 10, PECHS',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'order finalize kro',
        ]);

        $this->assertArrayHasKey('error', $result);
        $this->assertEquals('FULFILLMENT_SELECTION_REQUIRED', $result['error']);

        // Zero orders created
        $this->assertDatabaseMissing('restaurant_orders', [
            'conversation_id' => (string) $this->conversation->id,
        ]);
    }
}
