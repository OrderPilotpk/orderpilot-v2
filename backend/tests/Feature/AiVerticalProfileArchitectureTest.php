<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Profiles\RestaurantAiProfile;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiVerticalProfileArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_restaurant_business_receives_restaurant_profile_and_restaurant_tools(): void
    {
        $restaurant = Business::create([
            'name' => 'Grill & Chill Restaurant',
            'slug' => 'grill-chill',
            'type' => 'restaurant',
            'phone' => '+923001122334',
            'currency' => 'PKR',
        ]);

        /** @var AiProfileResolver $resolver */
        $resolver = app(AiProfileResolver::class);
        $profile = $resolver->resolve($restaurant);

        $this->assertInstanceOf(RestaurantAiProfile::class, $profile);
        $this->assertEquals('restaurant', $profile->getKey());

        $allowedTools = $profile->getAllowedTools($restaurant);
        $this->assertContains('Create_Order', $allowedTools);
        $this->assertContains('Get_Current_Order', $allowedTools);
        $this->assertContains('Add_To_Cart', $allowedTools);
        $this->assertContains('Get_Cart', $allowedTools);
        $this->assertContains('Browse_Catalog', $allowedTools);
        $this->assertContains('Business_Info', $allowedTools);
        $this->assertContains('Search_Knowledge', $allowedTools);

        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);
        $declarations = $registry->getGeminiDeclarations($allowedTools);

        $functionNames = collect($declarations[0]['functionDeclarations'] ?? [])
            ->pluck('name')
            ->all();

        $this->assertContains('Create_Order', $functionNames);
        $this->assertContains('Get_Current_Order', $functionNames);
        $this->assertContains('Add_To_Cart', $functionNames);

        $instructions = $profile->getSystemInstructions($restaurant);
        $this->assertStringContainsString('RESTAURANT SPECIFIC', $instructions);
        $this->assertStringContainsString('Create_Order', $instructions);
        $this->assertStringContainsString('Get_Current_Order', $instructions);
    }

    public function test_parameterless_get_cart_schema_serializes_properties_as_an_object(): void
    {
        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);
        $declarations = $registry->getGeminiDeclarations(['Get_Cart']);
        $getCart = $declarations[0]['functionDeclarations'][0] ?? [];

        $this->assertSame('Get_Cart', $getCart['name'] ?? null);
        $this->assertInstanceOf(\stdClass::class, $getCart['parameters']['properties'] ?? null);
        $this->assertStringContainsString('"properties":{}', json_encode($getCart, JSON_THROW_ON_ERROR));
    }

    public function test_non_restaurant_business_does_not_receive_restaurant_tools_or_prompt_rules(): void
    {
        $salon = Business::create([
            'name' => 'Glamour Studio & Spa',
            'slug' => 'glamour-studio',
            'type' => 'salon',
            'phone' => '+923009988776',
            'currency' => 'PKR',
        ]);

        /** @var AiProfileResolver $resolver */
        $resolver = app(AiProfileResolver::class);
        $profile = $resolver->resolve($salon);

        $this->assertNotInstanceOf(RestaurantAiProfile::class, $profile);
        $this->assertEquals('universal', $profile->getKey());

        $allowedTools = $profile->getAllowedTools($salon);

        // Allowed only universal tools
        $this->assertEquals(['Business_Info', 'Search_Knowledge'], $allowedTools);

        // Strictly no restaurant transactional tools
        $this->assertNotContains('Create_Order', $allowedTools);
        $this->assertNotContains('Get_Current_Order', $allowedTools);
        $this->assertNotContains('Add_To_Cart', $allowedTools);
        $this->assertNotContains('Get_Cart', $allowedTools);
        $this->assertNotContains('Add_Deal_To_Cart', $allowedTools);
        $this->assertNotContains('Browse_Catalog', $allowedTools);

        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);
        $declarations = $registry->getGeminiDeclarations($allowedTools);

        $functionNames = collect($declarations[0]['functionDeclarations'] ?? [])
            ->pluck('name')
            ->all();

        $this->assertEquals(['Business_Info', 'Search_Knowledge'], $functionNames);
        $this->assertNotContains('Create_Order', $functionNames);
        $this->assertNotContains('Get_Current_Order', $functionNames);

        // Tool execution boundary enforcement
        $execResult = $registry->execute('Create_Order', [], [
            'business_id' => (string) $salon->id,
        ], $allowedTools);

        $this->assertArrayHasKey('error', $execResult);
        $this->assertStringContainsString('not permitted', $execResult['error']);

        // Check instructions do NOT leak restaurant cart/order concepts
        $instructions = $profile->getSystemInstructions($salon);
        $this->assertStringNotContainsString('RESTAURANT SPECIFIC', $instructions);
        $this->assertStringNotContainsString('Create_Order', $instructions);
        $this->assertStringNotContainsString('Get_Cart', $instructions);
        $this->assertStringNotContainsString('Zinger', $instructions);
    }

    public function test_existing_restaurant_get_current_order_behavior_still_works(): void
    {
        $business = Business::create([
            'name' => 'Burger House Check',
            'slug' => 'burger-house-check',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Cust',
            'phone' => '+923009876543',
            'address' => 'Unit 7 Latifabad',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conversation->id,
            'order_number' => 'OP-0099',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'subtotal' => 1500.00,
            'total' => 1500.00,
            'payment_method' => 'easypaisa',
            'delivery_address' => 'Unit 7 Latifabad',
            'placed_at' => now(),
        ]);

        /** @var AiProfileResolver $resolver */
        $resolver = app(AiProfileResolver::class);
        $profile = $resolver->resolve($business);
        $allowedTools = $profile->getAllowedTools($business);

        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);
        $result = $registry->execute('Get_Current_Order', [], [
            'business_id' => (string) $business->id,
            'conversation_id' => (string) $conversation->id,
            'customer_id' => (string) $customer->id,
        ], $allowedTools);

        $this->assertTrue($result['found']);
        $this->assertEquals('OP-0099', $result['order_number']);
        $this->assertEquals('confirmed', $result['status']);
        $this->assertEquals('paid', $result['payment_status']);
        $this->assertEquals(1500.00, $result['total']);
    }
}
