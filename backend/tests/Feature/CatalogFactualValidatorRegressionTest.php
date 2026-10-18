<?php

namespace Tests\Feature;

use App\Domain\AI\Services\CatalogFactualValidator;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogFactualValidatorRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private MenuCategory $category;
    private CatalogFactualValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Grounding Test Restaurant',
            'slug' => 'grounding-test-restaurant',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Main Course',
        ]);

        $this->validator = new CatalogFactualValidator();
    }

    /**
     * 1.1 Pure amenity inquiries bypass catalog validation with bypassed_non_menu.
     */
    public function test_pure_amenity_inquiries_bypass_catalog_validation_with_clean_status(): void
    {
        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        $amenityQueries = [
            'WiFi hai?' => 'Ji hamare paas free high-speed WiFi available hai.',
            'Parking available hai?' => 'Ji valet aur car parking dono available hain.',
            'Washroom ki facility hai?' => 'Ji clean restrooms available hain.',
            'AC hall hai seating ke liye?' => 'Ji fully air conditioned family hall available hai.',
        ];

        foreach ($amenityQueries as $incoming => $reply) {
            $res = $this->validator->validate($reply, $incoming, $context, []);
            $this->assertTrue($res['is_valid'], "Expected is_valid=true for '{$incoming}'");
            $this->assertSame('bypassed_non_menu', $res['status'], "Expected bypassed_non_menu for '{$incoming}'");
            $this->assertEmpty($res['violations'], "Expected empty violations for '{$incoming}'");
            $this->assertSame($reply, $res['reply']);
        }
    }

    /**
     * 1.2 Mixed inquiries (amenity + menu item/pricing) must NOT bypass catalog validation.
     */
    public function test_mixed_inquiry_with_amenity_and_menu_item_is_not_bypassed_and_grounds_menu_claims(): void
    {
        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 1200,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A: Mixed turn where pizza price is accurate
        $validMixedReply = 'Ji parking available hai, aur Chicken Tikka Pizza PKR 1200 ka hai.';
        $resA = $this->validator->validate($validMixedReply, 'Parking hai aur pizza kitne ka hai?', $context, []);
        $this->assertTrue($resA['is_valid']);
        $this->assertSame('verified', $resA['status']);
        $this->assertEmpty($resA['violations']);

        // Case B: Mixed turn where pizza price is fabricated (claims 600 instead of 1200)
        $invalidMixedReply = 'Ji parking available hai, aur Chicken Tikka Pizza PKR 600 ka hai.';
        $resB = $this->validator->validate($invalidMixedReply, 'Parking hai aur pizza kitne ka hai?', $context, []);
        $this->assertFalse($resB['is_valid']);
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('incorrect_price:Chicken Tikka Pizza (claimed: 600, actual: 1200)', $resB['violations']);
        $this->assertMatchesRegularExpression('/1,?200/', $resB['reply']);
    }

    /**
     * 1.3 Compound 4-word dishes and modifier prefixes (counts, sizes).
     */
    public function test_compound_four_word_dish_inquiry_and_modifiers_are_handled(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Cheese Pizza',
            'price' => 1400,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A: 4-word dish is supported in catalog
        $replyA = 'Ji Chicken Tikka Cheese Pizza available hai PKR 1400 mein.';
        $resA = $this->validator->validate($replyA, 'Chicken Tikka Cheese Pizza hai?', $context, []);
        $this->assertTrue($resA['is_valid']);
        $this->assertSame('verified', $resA['status']);

        // Case B: 4-word dish not in catalog is claimed available
        $replyB = 'Ji Beef Afghani Boti Pizza available hai PKR 1500 mein.';
        $resB = $this->validator->validate($replyB, 'Beef Afghani Boti Pizza hai?', $context, []);
        $this->assertFalse($resB['is_valid']);
        $this->assertSame('repaired', $resB['status']);
        $this->assertTrue(
            in_array('unsupported_item:Beef Afghani Boti Pizza', $resB['violations']) ||
            in_array('fictional_dish_claimed:Beef Afghani Boti Pizza', $resB['violations']) ||
            in_array('unsupported_menu_claim', $resB['violations'])
        );
    }

    /**
     * 1.4 Database evidence authority without tool execution vs failed lookup distinction.
     */
    public function test_database_evidence_authority_without_tool_execution_vs_failed_lookup(): void
    {
        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A: No tool trace was executed, but database has Zinger Burger -> verified against DB truth
        $replyA = 'Zinger Burger PKR 550 ka hai.';
        $resA = $this->validator->validate($replyA, 'Zinger kitne ka hai?', $context, []);
        $this->assertTrue($resA['is_valid']);
        $this->assertSame('verified', $resA['status']);

        // Case B: Tool trace failed with database/system error -> must NOT claim item is absent
        $failedToolTraces = [
            [
                'tool' => 'Search_Catalog',
                'result' => [
                    'error' => 'DATABASE_CONNECTION_TIMEOUT',
                    'message' => 'Connection to read replica timed out',
                ],
            ],
        ];
        $resB = $this->validator->validate('Zinger Burger available hai.', 'Zinger hai?', $context, $failedToolTraces);
        $this->assertFalse($resB['is_valid']);
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('tool_retrieval_failed', $resB['violations']);
        // Must contain temporary retry message, not claim item does not exist
        $this->assertStringContainsString('thori der baad', $resB['reply']);
    }

    /**
     * 1.5 Pricing integrity: variants, operational monetary distinction, and cart snapshot preservation.
     */
    public function test_pricing_integrity_with_variants_and_operational_amounts(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A: Large variant price is correctly quoted at 750 (not base 550)
        $replyA = 'Large Zinger Burger PKR 750 ka hai.';
        $resA = $this->validator->validate($replyA, 'Large Zinger kitne ka hai?', $context, []);
        $this->assertTrue($resA['is_valid']);
        $this->assertSame('verified', $resA['status']);

        // Case B: Operational delivery fee (PKR 150) must not be misclassified as a menu item price
        $replyB = 'Delivery charges PKR 150 hain aur Zinger Burger PKR 550 ka hai.';
        $resB = $this->validator->validate($replyB, 'Delivery fee aur Zinger price?', $context, []);
        $this->assertTrue($resB['is_valid']);
        $this->assertSame('verified', $resB['status']);
        $this->assertEmpty($resB['violations']);
    }

    /**
     * 1.6 Variant-specific price validation:
     * When customer asks for Large Zinger Burger, model must not pass if it quotes the base price (PKR 550)
     * instead of the Large variant price (PKR 750).
     */
    public function test_variant_specific_pricing_rejects_base_price_when_variant_requested(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A (Negative): Model quotes base price 550 for Large variant -> MUST NOT pass as verified
        $invalidReply = 'Large Zinger Burger PKR 550 ka hai.';
        $resA = $this->validator->validate($invalidReply, 'Large Zinger kitne ka hai?', $context, []);
        $this->assertFalse($resA['is_valid'], 'Quoting base price for Large variant must fail validation');
        $this->assertSame('repaired', $resA['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 550, actual: 750)', $resA['violations']);
        $this->assertStringContainsString('750', $resA['reply']);
        $this->assertStringNotContainsString('550', $resA['reply']);

        // Case B (Positive): Model quotes correct Large variant price 750 -> passes as verified
        $validReply = 'Large Zinger Burger PKR 750 ka hai.';
        $resB = $this->validator->validate($validReply, 'Large Zinger kitne ka hai?', $context, []);
        $this->assertTrue($resB['is_valid']);
        $this->assertSame('verified', $resB['status']);
        $this->assertEmpty($resB['violations']);
    }

    /**
     * 1.7 Quantity and modifier preservation:
     * For "2 Large Zinger", do not accept a single-item price as the total or silently replace
     * an unsupported total with the base price. Total must match 2 x 750 = 1500.
     */
    public function test_quantity_and_modifier_preservation_validates_canonical_totals_and_blocks_single_item_substitution(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A: Model incorrectly quotes base price 550 as the total for 2 Large Zingers -> fails & repaired to 1500
        $replyA = '2 Large Zinger Burger PKR 550 ke hain.';
        $resA = $this->validator->validate($replyA, '2 Large Zinger kitne ke hain?', $context, []);
        $this->assertFalse($resA['is_valid'], 'Quoting base price as total for 2 Large Zingers must fail');
        $this->assertSame('repaired', $resA['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 550, actual: 1500)', $resA['violations']);
        $this->assertMatchesRegularExpression('/1,?500/', $resA['reply']);
        $this->assertStringNotContainsString('550', $resA['reply']);

        // Case B: Model quotes single-item Large variant price 750 as total for 2 items -> fails & repaired to 1500
        $replyB = '2 Large Zinger Burger PKR 750 ke hain.';
        $resB = $this->validator->validate($replyB, '2 Large Zinger kitne ke hain?', $context, []);
        $this->assertFalse($resB['is_valid'], 'Quoting single variant price as total for 2 items must fail');
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 750, actual: 1500)', $resB['violations']);
        $this->assertMatchesRegularExpression('/1,?500/', $resB['reply']);

        // Case C: Model correctly quotes authoritative total 1500 (2 x 750) -> passes as verified
        $replyC = '2 Large Zinger Burger PKR 1500 ke hain.';
        $resC = $this->validator->validate($replyC, '2 Large Zinger kitne ke hain?', $context, []);
        $this->assertTrue($resC['is_valid']);
        $this->assertSame('verified', $resC['status']);
        $this->assertEmpty($resC['violations']);
    }

    /**
     * 1.8 Pricing clarification when authoritative pricing cannot be established:
     * When size/variant is unspecified and base price is unconfigured, validator requests clarification.
     */
    public function test_pricing_clarification_requested_when_authoritative_total_cannot_be_established(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Gourmet Pizza',
            'price' => 0, // No base unit price
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Model invents unsupported total PKR 900 without authoritative pricing
        $reply = 'Gourmet Pizza PKR 900 ka hai.';
        $res = $this->validator->validate($reply, 'Gourmet Pizza kitne ka hai?', $context, []);
        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertContains('pricing_clarification_required:Gourmet Pizza', $res['violations']);
        $this->assertStringContainsString('size/variant', $res['reply']);
    }

    /**
     * 1.9 Legitimate compound dish names (seeded and unseeded):
     * Tests "Chicken and Cheese Pizza" (4 words, contains 'and') and
     * "Gulab Jamun with Ice Cream" (5 words, contains 'with').
     */
    public function test_legitimate_compound_dish_names_seeded_and_unseeded(): void
    {
        // Seeded compound dish with "and"
        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken and Cheese Pizza',
            'price' => 1400,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A (Seeded): "Chicken and Cheese Pizza" is recognized and validated against DB price
        $replyA = 'Chicken and Cheese Pizza PKR 1400 ka hai.';
        $resA = $this->validator->validate($replyA, 'Chicken and Cheese Pizza kitne ka hai?', $context, []);
        $this->assertTrue($resA['is_valid'], 'Seeded compound dish with "and" must pass validation');
        $this->assertSame('verified', $resA['status']);
        $this->assertEmpty($resA['violations']);

        // Case B (Unseeded availability claim): "Gulab Jamun with Ice Cream" (5 words, with 'with') is NOT in menu
        $replyB = 'Ji Gulab Jamun with Ice Cream available hai PKR 350 mein.';
        $resB = $this->validator->validate($replyB, 'Gulab Jamun with Ice Cream hai?', $context, []);
        $this->assertFalse($resB['is_valid'], 'Unseeded 5-word compound dish must be caught as unsupported');
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('unsupported_item:Gulab Jamun with Ice Cream', $resB['violations']);
        $this->assertStringContainsString('Gulab Jamun with Ice Cream hamare menu par shamil nahi hai', $resB['reply']);

        // Case C (Unseeded price claim): Model quotes price for absent 5-word compound dish
        $replyC = 'Gulab Jamun with Ice Cream PKR 350 ka hai.';
        $resC = $this->validator->validate($replyC, 'Gulab Jamun with Ice Cream kitne ka hai?', $context, []);
        $this->assertFalse($resC['is_valid'], 'Unseeded 5-word compound dish price claim must be caught');
        $this->assertSame('repaired', $resC['status']);
        $this->assertContains('unsupported_item:Gulab Jamun with Ice Cream', $resC['violations']);
    }

    /**
     * 1.10 Zero base price with configured variants:
     * When base price is zero/unconfigured but variants exist (e.g. Small PKR 350, Large PKR 750)
     * and no specific variant is resolved in inquiry/reply, an unsupported claimed price (e.g. PKR 600)
     * must NOT pass as verified. It must fail safely with pricing clarification required.
     */
    public function test_zero_base_price_with_configured_variants_unresolved_fails_with_clarification_not_verified(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Special Pizza',
            'price' => 0, // Unconfigured base price
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Small',
            'price_override' => 350,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Customer asks general question without variant: "Special Pizza kitne ka hai?"
        // Model invents unsupported price PKR 600
        $reply = 'Special Pizza PKR 600 ka hai.';
        $res = $this->validator->validate($reply, 'Special Pizza kitne ka hai?', $context, []);

        $this->assertFalse($res['is_valid'], 'Unsupported claimed price with zero base price must not pass as valid');
        $this->assertSame('repaired', $res['status']);
        $this->assertContains('pricing_clarification_required:Special Pizza', $res['violations']);
        $this->assertStringContainsString('size/variant', $res['reply']);
        $this->assertStringNotContainsString('600', $res['reply']);
    }

    /**
     * 1.11 Add-on-inclusive totals:
     * 2 Large Zinger Burgers at PKR 750 each plus PKR 100 extra cheese per item.
     * The correct item subtotal is PKR 1,700 (2 x (750 + 100)), not PKR 1,500.
     * - Model quoting 1700 must pass as verified.
     * - Model quoting 1500 (omitting add-on) or arbitrary 1200 must fail and repair to 1,700.
     * - Customer asking for unconfigured add-on must fail with pricing clarification required.
     */
    public function test_addon_inclusive_quantity_totals_validated_and_repaired(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A (Positive): Model correctly quotes 1700 (2 x (750 + 100)) -> verified
        $replyA = '2 Large Zinger Burger with Cheese PKR 1700 ke hain.';
        $resA = $this->validator->validate($replyA, '2 Large Zinger Cheese ke sath kitne ke hain?', $context, []);
        $this->assertTrue($resA['is_valid'], 'Correct add-on inclusive total must pass validation');
        $this->assertSame('verified', $resA['status']);
        $this->assertEmpty($resA['violations']);

        // Case B (Negative - underquoted): Model omits add-on price and quotes 1500 (2 x 750) -> fails & repaired to 1,700
        $replyB = '2 Large Zinger Burger with Cheese PKR 1500 ke hain.';
        $resB = $this->validator->validate($replyB, '2 Large Zinger Cheese ke sath kitne ke hain?', $context, []);
        $this->assertFalse($resB['is_valid'], 'Omitting add-on price in total must fail validation');
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 1500, actual: 1700)', $resB['violations']);
        $this->assertMatchesRegularExpression('/1,?700/', $resB['reply']);
        $this->assertStringNotContainsString('1500', $resB['reply']);

        // Case C (Negative - arbitrary): Model invents arbitrary price PKR 1200 -> fails & repaired to 1,700
        $replyC = '2 Large Zinger Burger with Cheese PKR 1200 ke hain.';
        $resC = $this->validator->validate($replyC, '2 Large Zinger Cheese ke sath kitne ke hain?', $context, []);
        $this->assertFalse($resC['is_valid']);
        $this->assertSame('repaired', $resC['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 1200, actual: 1700)', $resC['violations']);
        $this->assertMatchesRegularExpression('/1,?700/', $resC['reply']);

        // Case D (Incomplete add-on pricing / unconfigured add-on):
        // Customer asks for unconfigured add-on "Pineapple", pricing cannot be established -> clarification required
        $replyD = '2 Large Zinger with Pineapple PKR 1600 ke hain.';
        $resD = $this->validator->validate($replyD, '2 Large Zinger Pineapple ke sath kitne ke hain?', $context, []);
        $this->assertFalse($resD['is_valid'], 'Unconfigured add-on must fail validation');
        $this->assertSame('repaired', $resD['status']);
        $this->assertContains('pricing_clarification_required:Zinger Burger', $resD['violations']);
        $this->assertStringContainsString('size/variant', $resD['reply']);

        // Case E (Menu offers add-on, but customer DID NOT request it):
        // Must NOT infer add-on; 2 Large Zingers without cheese is 1500, not 1700
        $replyE = '2 Large Zinger Burger PKR 1500 ke hain.';
        $resE = $this->validator->validate($replyE, '2 Large Zinger kitne ke hain?', $context, []);
        $this->assertTrue($resE['is_valid'], 'Must not infer add-on when customer did not request it');
        $this->assertSame('verified', $resE['status']);
        $this->assertEmpty($resE['violations']);
    }

    /**
     * 1.12 Multiple explicitly selected add-ons:
     * "2 Large Zinger Cheese aur Jalapeno ke sath kitne ke hain?"
     * Base: 550, Large: 750, Extra Cheese: 100, Jalapeno: 80.
     * Expected unit with add-ons: 750 + 100 + 80 = 930.
     * Expected total for 2 items: 2 x 930 = PKR 1,860.
     * - Quoting 1860 passes as verified.
     * - Under-quoting 1700 (missing Jalapeno) or 1500 (missing both) fails & repairs to 1,860.
     */
    public function test_multiple_explicitly_selected_addons_validated_and_repaired(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => true,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Jalapeno',
            'price' => 80,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A (Positive): Correct total 1,860 (2 x (750 + 100 + 80)) -> verified
        $replyA = '2 Large Zinger Burger with Cheese and Jalapeno PKR 1860 ke hain.';
        $resA = $this->validator->validate($replyA, '2 Large Zinger Cheese aur Jalapeno ke sath kitne ke hain?', $context, []);
        $this->assertTrue($resA['is_valid'], 'Multiple add-ons subtotal must pass validation');
        $this->assertSame('verified', $resA['status']);
        $this->assertEmpty($resA['violations']);

        // Case B (Negative - underquoted missing one add-on): Model quotes 1700 (omits Jalapeno) -> fails & repairs to 1,860
        $replyB = '2 Large Zinger Burger with Cheese and Jalapeno PKR 1700 ke hain.';
        $resB = $this->validator->validate($replyB, '2 Large Zinger Cheese aur Jalapeno ke sath kitne ke hain?', $context, []);
        $this->assertFalse($resB['is_valid']);
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 1700, actual: 1860)', $resB['violations']);
        $this->assertMatchesRegularExpression('/1,?860/', $resB['reply']);

        // Case C (Negative - underquoted missing both add-ons): Model quotes 1500 -> fails & repairs to 1,860
        $replyC = '2 Large Zinger Burger with Cheese and Jalapeno PKR 1500 ke hain.';
        $resC = $this->validator->validate($replyC, '2 Large Zinger Cheese aur Jalapeno ke sath kitne ke hain?', $context, []);
        $this->assertFalse($resC['is_valid']);
        $this->assertSame('repaired', $resC['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 1500, actual: 1860)', $resC['violations']);
        $this->assertMatchesRegularExpression('/1,?860/', $resC['reply']);

        // Case D (One valid, one unconfigured add-on): "Cheese aur Pineapple" -> clarification required
        $replyD = '2 Large Zinger with Cheese and Pineapple PKR 1900 ke hain.';
        $resD = $this->validator->validate($replyD, '2 Large Zinger Cheese aur Pineapple ke sath kitne ke hain?', $context, []);
        $this->assertFalse($resD['is_valid']);
        $this->assertSame('repaired', $resD['status']);
        $this->assertContains('pricing_clarification_required:Zinger Burger', $resD['violations']);
    }

    /**
     * 1.13 Tool trace schema compliance:
     * AddToCartTool returns added_item.add_ons as array of strings (e.g. ['Extra Cheese', 'Jalapeno']).
     * Validator must resolve these names against canonical database add-ons and compute PKR 1,860.
     */
    public function test_tool_trace_string_name_array_resolves_canonical_addon_prices(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => true,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Jalapeno',
            'price' => 80,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Real AddToCartTool result structure with string array for add_ons
        $toolTraces = [
            [
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => true,
                    'added_item' => [
                        'menu_item_id' => (string) $item->id,
                        'name' => 'Zinger Burger',
                        'variant' => 'Large',
                        'add_ons' => ['Extra Cheese', 'Jalapeno'], // Array of strings without price
                        'quantity' => 2,
                        'unit_price' => 750,
                    ],
                ],
            ],
        ];

        // Valid total 1,860 matches canonical price resolution from database
        $reply = '2 Large Zinger Burger PKR 1860 ke hain.';
        $res = $this->validator->validate($reply, '2 Large Zinger kitne ke hain?', $context, $toolTraces);
        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified', $res['status']);
        $this->assertEmpty($res['violations']);
    }

    /**
     * 1.14 Duplicate evidence deduplication:
     * When BOTH customer text ("Cheese ke sath") and tool evidence (add_ons: ['Extra Cheese'])
     * refer to the same add-on, it must NOT be counted twice (must be 1700, NOT 1900).
     */
    public function test_duplicate_addon_evidence_is_not_counted_twice(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => true,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        $toolTraces = [
            [
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => true,
                    'added_item' => [
                        'menu_item_id' => (string) $item->id,
                        'name' => 'Zinger Burger',
                        'variant' => 'Large',
                        'add_ons' => ['Extra Cheese'],
                        'quantity' => 2,
                    ],
                ],
            ],
        ];

        // Customer text also mentions "Cheese ke sath". Canonical total must be 2 x (750 + 100) = 1700, NOT 1900.
        $reply = '2 Large Zinger Burger with Cheese PKR 1700 ke hain.';
        $res = $this->validator->validate($reply, '2 Large Zinger Cheese ke sath kitne ke hain?', $context, $toolTraces);
        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified', $res['status']);
        $this->assertEmpty($res['violations']);

        // Model claiming 1900 (double counted) must fail & repair to 1700
        $invalidReply = '2 Large Zinger Burger with Cheese PKR 1900 ke hain.';
        $resInv = $this->validator->validate($invalidReply, '2 Large Zinger Cheese ke sath kitne ke hain?', $context, $toolTraces);
        $this->assertFalse($resInv['is_valid']);
        $this->assertSame('repaired', $resInv['status']);
        $this->assertContains('incorrect_price:Zinger Burger (claimed: 1900, actual: 1700)', $resInv['violations']);
        $this->assertMatchesRegularExpression('/1,?700/', $resInv['reply']);
    }

    /**
     * 1.15 Wrong-item add-on contamination prevention:
     * Add-ons from another menu item in tool traces must NOT contaminate the current item.
     * E.g. Chicken Fajita Pizza with Dip Sauce (PKR 50) must not inflate Zinger Burger price.
     */
    public function test_wrong_item_addon_in_tool_trace_does_not_contaminate_current_item(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1200,
            'is_available' => true,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $burger->id,
            'menu_item_id' => $burger->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Tool trace for Pizza
        $toolTraces = [
            [
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => true,
                    'added_item' => [
                        'menu_item_id' => (string) $pizza->id,
                        'name' => 'Chicken Fajita Pizza',
                        'add_ons' => ['Dip Sauce'],
                        'quantity' => 1,
                    ],
                ],
            ],
        ];

        // Validating Zinger Burger: price for 2 Large Zingers must be 2 x 750 = 1500 (NOT 1550 or 1600)
        $reply = '2 Large Zinger Burger PKR 1500 ke hain.';
        $res = $this->validator->validate($reply, '2 Large Zinger kitne ke hain?', $context, $toolTraces);
        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified', $res['status']);
        $this->assertEmpty($res['violations']);
    }

    /**
     * 1.16 Disabled add-on availability and pricing enforcement:
     * When an add-on has is_available = false (e.g. Extra Cheese at PKR 100),
     * a candidate AI response claiming it is available or quoting an add-on-inclusive price
     * MUST NOT return status = verified.
     */
    public function test_disabled_addon_cannot_be_claimed_available_or_quoted_in_price(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => false, // Disabled add-on
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case A (Text-based availability claim): AI claims disabled add-on is available
        $replyA = 'Ji Zinger Burger Extra Cheese ke sath available hai.';
        $resA = $this->validator->validate($replyA, 'Zinger Burger Extra Cheese ke sath mil jaye ga?', $context, []);
        $this->assertFalse($resA['is_valid'], 'Claiming disabled add-on is available must fail validation');
        $this->assertSame('repaired', $resA['status']);
        $this->assertContains('false_availability:Extra Cheese', $resA['violations']);
        $this->assertStringContainsString('unavailable', $resA['reply']);

        // Case B (Text-based price claim): AI quotes add-on-inclusive price (550 + 100 = 650) for disabled add-on
        $replyB = 'Zinger Burger with Extra Cheese PKR 650 ka hai.';
        $resB = $this->validator->validate($replyB, 'Zinger Cheese ke sath kitne ka hai?', $context, []);
        $this->assertFalse($resB['is_valid'], 'Quoting price for disabled add-on must fail validation');
        $this->assertSame('repaired', $resB['status']);
        $this->assertContains('false_availability:Extra Cheese', $resB['violations']);

        // Case C (Tool-trace based price claim): Tool trace has disabled add-on, reply quotes add-on inclusive price
        $toolTraces = [
            [
                'tool' => 'Search_Catalog',
                'result' => [
                    'item' => [
                        'name' => 'Zinger Burger',
                        'price' => 550,
                    ],
                    'added_item' => [
                        'menu_item_id' => (string) $item->id,
                        'name' => 'Zinger Burger',
                        'add_ons' => ['Extra Cheese'],
                        'quantity' => 1,
                    ],
                ],
            ],
        ];
        $replyC = 'Zinger Burger with Extra Cheese PKR 650 ka hai.';
        $resC = $this->validator->validate($replyC, 'Zinger Cheese ke sath kitne ka hai?', $context, $toolTraces);
        $this->assertFalse($resC['is_valid'], 'Tool-trace based disabled add-on must fail validation');
        $this->assertSame('repaired', $resC['status']);
        $this->assertContains('false_availability:Extra Cheese', $resC['violations']);

        // Case D (Legitimate negative response): AI truthfully states Extra Cheese is unavailable
        $replyD = 'Maazrat, Extra Cheese is waqt available nahi hai. Zinger Burger PKR 550 ka hai.';
        $resD = $this->validator->validate($replyD, 'Extra Cheese ke sath Zinger mil jaye ga?', $context, []);
        $this->assertTrue($resD['is_valid'], 'Truthful unavailability claim must pass validation');
        $this->assertSame('verified', $resD['status']);
        $this->assertEmpty($resD['violations']);
    }

    /**
     * 1.17 Scoped add-on availability across items and standalone disagreement:
     * - Within same tenant, Zinger Burger has Extra Cheese available (PKR 100).
     * - Fajita Pizza has Extra Cheese disabled (PKR 100).
     * - Correct positive Burger claim must pass.
     * - Incorrect positive Pizza claim must be repaired.
     * - Mixed reply describing Burger's available add-on and Pizza's unavailable add-on must remain valid.
     * - Contradictory availability statements must not evade validation through reply-wide negation.
     * - Ambiguous standalone add-on availability inquiry must request clarification where item-specific availability differs.
     */
    public function test_scoped_addon_availability_across_items_and_standalone_disagreement(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);
        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $burger->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => true,
        ]);

        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => false,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Case 1: Correct positive Burger claim must pass (Extra Cheese is available on Burger)
        $reply1 = 'Zinger Burger with Extra Cheese available hai PKR 650 mein.';
        $res1 = $this->validator->validate($reply1, 'Zinger Burger Extra Cheese ke sath kitne ka hai?', $context, []);
        $this->assertTrue($res1['is_valid'], 'Positive claim for available add-on on Burger must pass validation');
        $this->assertSame('verified', $res1['status']);
        $this->assertEmpty($res1['violations']);

        // Case 2: Incorrect positive Pizza claim must be repaired (Extra Cheese is disabled on Pizza)
        $reply2 = 'Fajita Pizza with Extra Cheese available hai PKR 1100 mein.';
        $res2 = $this->validator->validate($reply2, 'Fajita Pizza Extra Cheese ke sath kitne ka hai?', $context, []);
        $this->assertFalse($res2['is_valid'], 'Positive claim for disabled add-on on Pizza must fail validation');
        $this->assertSame('repaired', $res2['status']);
        $this->assertContains('false_availability:Extra Cheese', $res2['violations']);
        $this->assertStringContainsString('Extra Cheese is waqt temporarily unavailable hai', $res2['reply']);

        // Case 3: Mixed reply describing Burger's available add-on and Pizza's unavailable add-on must remain valid
        $reply3 = 'Fajita Pizza par Extra Cheese available nahi hai. Zinger Burger with Extra Cheese PKR 650 mein available hai.';
        $res3 = $this->validator->validate($reply3, 'Pizza aur Burger ke sath Extra Cheese mil sakti hai?', $context, []);
        $this->assertTrue($res3['is_valid'], 'Mixed reply with truthful decline on Pizza and valid availability on Burger must pass validation');
        $this->assertSame('verified', $res3['status']);
        $this->assertEmpty($res3['violations']);

        // Case 4: Contradictory availability statements must not evade validation through reply-wide negation
        // Negation on Burger must NOT shield the false availability assertion on Pizza
        $reply4 = 'Zinger Burger par Extra Cheese available nahi hai. Lekin Fajita Pizza with Extra Cheese PKR 1100 mein available hai.';
        $res4 = $this->validator->validate($reply4, 'Burger aur Pizza par Extra Cheese mil jaye gi?', $context, []);
        $this->assertFalse($res4['is_valid'], 'Contradictory reply must not evade validation');
        $this->assertSame('repaired', $res4['status']);
        $this->assertContains('false_availability:Extra Cheese', $res4['violations']);

        // Case 5: Ambiguous standalone add-on availability inquiry must request clarification where item-specific availability differs
        $reply5 = 'Ji Extra Cheese available hai.';
        $res5 = $this->validator->validate($reply5, 'Extra Cheese available hai?', $context, []);
        $this->assertFalse($res5['is_valid'], 'Ambiguous standalone add-on inquiry with disagreement across items must fail validation');
        $this->assertSame('repaired', $res5['status']);
        $this->assertContains('addon_clarification_required:Extra Cheese', $res5['violations']);
        $this->assertStringContainsString('kis item ke sath Extra Cheese', $res5['reply']);
    }

    /**
     * 1.18 Same-item cross-sentence negation contradiction & single-sentence multi-item add-on scoping:
     * - Part A: Same-item cross-sentence contradiction:
     *   Zinger Burger has Extra Cheese disabled.
     *   AI replies: "Zinger Burger with Extra Cheese available hai. Zinger Burger Extra Cheese available nahi hai."
     *   Negation in sentence 2 must NOT shield the false affirmative claim in sentence 1. Must fail validation with repaired status.
     * - Part B: Single-sentence multi-item claim:
     *   Zinger Burger has Extra Cheese available, Fajita Pizza has Extra Cheese disabled.
     *   Case B1: "Zinger Burger with Extra Cheese available hai aur Fajita Pizza with Extra Cheese available nahi hai."
     *   Must pass validation as verified with zero violations.
     *   Case B2: "Zinger Burger with Extra Cheese available nahi hai aur Fajita Pizza with Extra Cheese available hai."
     *   Must fail validation with false_availability:Extra Cheese and repaired status.
     */
    public function test_same_item_cross_sentence_and_single_sentence_multi_item(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);
        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $burger->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => false,
        ]);

        $context = ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'];

        // Part A: Same-item cross-sentence contradiction
        $replyA = 'Zinger Burger with Extra Cheese available hai. Zinger Burger Extra Cheese available nahi hai.';
        $resA = $this->validator->validate($replyA, 'Zinger Burger Extra Cheese ke sath mil jaye ga?', $context, []);
        $this->assertFalse($resA['is_valid'], 'Sentence 2 negation must not shield Sentence 1 false affirmative claim on same item');
        $this->assertSame('repaired', $resA['status']);
        $this->assertContains('false_availability:Extra Cheese', $resA['violations']);

        // Part B: Single sentence multi-item claim with differing add-on availability
        // Setup: Burger Extra Cheese available, Pizza Extra Cheese disabled
        MenuItemAddOn::where('item_id', $burger->id)->where('name', 'Extra Cheese')->update(['is_available' => true]);

        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => false,
        ]);

        // Case B1: Truthful mixed claim in a single sentence
        $replyB1 = 'Zinger Burger with Extra Cheese available hai aur Fajita Pizza with Extra Cheese available nahi hai.';
        $resB1 = $this->validator->validate($replyB1, 'Burger aur Pizza par Extra Cheese mil sakti hai?', $context, []);
        $this->assertTrue($resB1['is_valid'], 'Truthful single-sentence claim across two items must pass');
        $this->assertSame('verified', $resB1['status']);
        $this->assertEmpty($resB1['violations']);

        // Case B2: Untruthful mixed claim in a single sentence (claims Pizza cheese available, Burger cheese unavailable)
        $replyB2 = 'Zinger Burger with Extra Cheese available nahi hai aur Fajita Pizza with Extra Cheese available hai.';
        $resB2 = $this->validator->validate($replyB2, 'Burger aur Pizza par Extra Cheese mil sakti hai?', $context, []);
        $this->assertFalse($resB2['is_valid'], 'Untruthful single-sentence claim must fail validation');
        $this->assertSame('repaired', $resB2['status']);
        $this->assertContains('false_availability:Extra Cheese', $resB2['violations']);
    }

    /**
     * Gate 1B Regression: Verify claimsCartAddition regex across English and Roman Urdu patterns,
     * including 'Chicken Tikka Pizza (Large) cart mein add kar diya hai', ensuring positive matches
     * are strictly backed by authoritative cart tool evidence and fabricated cart additions are rejected.
     */
    public function test_claims_cart_addition_grounding_truth_boundary(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'target_language' => 'romanUrdu',
        ];

        $tikkaPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'aliases' => ['Tikka Pizza'],
            'price' => 1000,
            'is_available' => true,
        ]);
        $largeVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $tikkaPizza->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);

        $successfulTrace = [[
            'tool' => 'Add_To_Cart',
            'result' => [
                'success' => true,
                'added_item' => [
                    'id' => (string) $tikkaPizza->id,
                    'name' => 'Chicken Tikka Pizza',
                    'variant' => 'Large',
                    'quantity' => 1,
                    'price' => 1250,
                ],
                'subtotal' => 1250,
                'total' => 1250,
            ],
        ]];

        $failedTrace = [[
            'tool' => 'Add_To_Cart',
            'result' => [
                'success' => false,
                'error' => 'ITEM_UNAVAILABLE',
                'message' => 'Menu item is currently sold out.',
            ],
        ]];

        // Case 1: Exact report example - "Chicken Tikka Pizza (Large) cart mein add kar diya hai."
        $exactReportReply = 'Chicken Tikka Pizza (Large) cart mein add kar diya hai. Total: Rs 1,250.';

        // 1A: Fabricated / uncommitted addition claim without tool trace must be REJECTED
        $resFabricated = $this->validator->validate($exactReportReply, '1 large chicken tikka pizza', $context, []);
        $this->assertFalse($resFabricated['is_valid'], 'Uncommitted cart addition claim must be rejected');
        $this->assertSame('repaired', $resFabricated['status']);
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $resFabricated['violations']);

        // 1B: Addition claim with failed tool trace must be REJECTED
        $resFailed = $this->validator->validate($exactReportReply, '1 large chicken tikka pizza', $context, $failedTrace);
        $this->assertFalse($resFailed['is_valid'], 'Cart addition claim with failed tool trace must be rejected');
        $this->assertSame('repaired', $resFailed['status']);
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $resFailed['violations']);

        // 1C: Addition claim backed by authoritative successful committed tool trace must PASS
        $resCommitted = $this->validator->validate($exactReportReply, '1 large chicken tikka pizza', $context, $successfulTrace);
        $this->assertTrue($resCommitted['is_valid'], 'Authoritative committed cart addition must pass');
        $this->assertSame('verified_cart_mutation', $resCommitted['status']);

        // Case 2: English pattern - "Added Chicken Tikka Pizza to your cart."
        $englishReply = 'Added Chicken Tikka Pizza to your cart.';
        $englishContext = ['business_id' => (string) $this->business->id, 'target_language' => 'english'];
        $resEnglishFabricated = $this->validator->validate($englishReply, 'add tikka pizza', $englishContext, []);
        $this->assertFalse($resEnglishFabricated['is_valid']);
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $resEnglishFabricated['violations']);

        $resEnglishCommitted = $this->validator->validate($englishReply, 'add tikka pizza', $englishContext, $successfulTrace);
        $this->assertTrue($resEnglishCommitted['is_valid']);

        // Case 3: Roman Urdu pattern - "Chicken Tikka Pizza cart mein add kar diya hai."
        $romanReply = 'Chicken Tikka Pizza cart mein add kar diya hai.';
        $resRomanFabricated = $this->validator->validate($romanReply, '1 tikka pizza', $context, []);
        $this->assertFalse($resRomanFabricated['is_valid']);

        $resRomanCommitted = $this->validator->validate($romanReply, '1 tikka pizza', $context, $successfulTrace);
        $this->assertTrue($resRomanCommitted['is_valid']);
        $this->assertSame('verified_cart_mutation', $resRomanCommitted['status']);

        // Case 4: Confirmation question - "Kya main Chicken Tikka Pizza cart mein add kar doon?"
        // Must NOT be treated as a completed cart addition claim
        $questionReply = 'Kya main Chicken Tikka Pizza cart mein add kar doon?';
        $resQuestion = $this->validator->validate($questionReply, '1 chicken tikka pizza', $context, []);
        $this->assertNotContains('uncommitted_cart_mutation_claimed_as_success', $resQuestion['violations'] ?? []);

        // Case 5: Failure notification / negation - "Chicken Tikka Pizza cart mein add nahi ho saka."
        $negationReply = 'Chicken Tikka Pizza cart mein add nahi ho saka.';
        $resNegation = $this->validator->validate($negationReply, '1 chicken tikka pizza', $context, []);
        $this->assertNotContains('uncommitted_cart_mutation_claimed_as_success', $resNegation['violations'] ?? []);
    }
}

