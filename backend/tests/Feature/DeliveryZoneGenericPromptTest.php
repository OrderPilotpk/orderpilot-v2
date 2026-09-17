<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryZoneGenericPromptTest extends TestCase
{
    use RefreshDatabase;

    private RestaurantCartService $cartService;
    private AiProfileResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cartService = app(RestaurantCartService::class);
        $this->resolver = app(AiProfileResolver::class);
    }

    /**
     * Test 1: Generated Restaurant AI instructions do NOT contain hardcoded dummy area/rate examples
     * and DO contain the generic zone-match priority and default delivery fee fallback rules.
     */
    public function test_restaurant_instructions_contain_generic_delivery_rules_without_hardcoded_examples(): void
    {
        $business = Business::create([
            'name' => 'Lahore Karahi Corner',
            'slug' => 'lahore-karahi-corner',
            'type' => 'restaurant',
            'phone' => '+923005554433',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 80.00,
                'delivery_zones' => [
                    [
                        'name' => 'Gulberg Sector',
                        'fee' => 120.00,
                        'keywords' => ['gulberg', 'main boulevard'],
                    ],
                ],
            ],
            'ai_enabled' => true,
        ]);

        $profile = $this->resolver->resolve($business);
        $instructions = $profile->getSystemInstructions($business);

        // 1. Assert hardcoded unconfigured area examples are NOT in instructions
        $this->assertStringNotContainsString('Auto Bhan', $instructions);
        $this->assertStringNotContainsString('Bismillah extension', $instructions);
        $this->assertStringNotContainsString('Latifabad', $instructions);
        $this->assertStringNotContainsString('Qasimabad', $instructions);

        // 2. Assert generic delivery rules are present
        $this->assertStringContainsString('CONFIGURED DELIVERY ZONES', $instructions);
        $this->assertStringContainsString('Gulberg Sector', $instructions);
        $this->assertStringContainsString('PKR 120', $instructions);
        $this->assertStringContainsString('default delivery fee (PKR 80)', $instructions);
        $this->assertStringContainsString('NEVER invent delivery areas, zones, or rates', $instructions);
    }

    /**
     * Test 2: Existing backend delivery resolver behavior is preserved:
     * - Matching configured zone returns zone fee
     * - Unmatched area returns business.metadata.delivery_fee fallback
     */
    public function test_delivery_resolver_zone_priority_and_default_fallback(): void
    {
        $business = Business::create([
            'name' => 'Islamabad Pizza',
            'slug' => 'islamabad-pizza',
            'type' => 'restaurant',
            'phone' => '+923004443322',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 90.00,
                'delivery_zones' => [
                    [
                        'name' => 'F-6 & F-7 Sector',
                        'fee' => 140.00,
                        'keywords' => ['f-6', 'f-7', 'super market'],
                    ],
                ],
            ],
            'ai_enabled' => true,
        ]);

        // 1. Matched zone -> zone fee (140)
        $matchedFee = $this->cartService->resolveDeliveryFee($business, 'House 12, Street 3, F-6/2, Islamabad');
        $this->assertEquals(140.00, $matchedFee);

        // 2. Unmatched area -> default fallback fee (90)
        $unmatchedFee = $this->cartService->resolveDeliveryFee($business, 'House 99, G-11, Islamabad');
        $this->assertEquals(90.00, $unmatchedFee);

        // 3. Null / empty area -> default fallback fee (90)
        $emptyFee = $this->cartService->resolveDeliveryFee($business, null);
        $this->assertEquals(90.00, $emptyFee);
    }
}
