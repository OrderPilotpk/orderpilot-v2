<?php

namespace App\Domain\AI\Evaluation\Fixtures;

use App\Domain\AI\Evaluation\Contracts\EvaluationFixture;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\KnowledgeFaq;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Services\ConversationService;
use Illuminate\Support\Str;

/**
 * Fictional restaurant tenant. All names, numbers and accounts are synthetic.
 */
class RestaurantDefaultFixture implements EvaluationFixture
{
    /**
     * name => [category, price, available, ingredients, variants[name => price], add_ons[name => price]]
     */
    private const MENU = [
        'Zinger Burger' => ['Burgers', 550, true, 'Crispy fried chicken fillet, lettuce, mayonnaise, sesame bun', [], ['Extra Cheese' => 80, 'Jalapenos' => 50]],
        'Beef Smash Burger' => ['Burgers', 750, true, 'Double smashed beef patty, cheddar, caramelized onions', [], []],
        'Chicken Tikka Pizza' => ['Pizza', 900, true, 'Chicken tikka, onions, capsicum, mozzarella', ['Small' => 900, 'Medium' => 1400, 'Large' => 1900], ['Extra Cheese' => 150]],
        'Chicken Biryani' => ['Rice', 450, true, 'Basmati rice, spiced chicken, raita on the side', [], []],
        'Fries' => ['Sides', 250, true, 'Salted potato fries', ['Regular' => 250, 'Large' => 350], []],
        'Fish and Chips' => ['Seafood', 1100, true, 'Battered fish fillet with fries and tartar sauce', [], []],
        'Mutton Karahi' => ['Karahi', 1800, false, 'Mutton cooked in tomato and green chilli', [], []],
        'Mint Margarita' => ['Drinks', 300, true, 'Fresh mint, lemon, crushed ice', [], []],
        'Coke' => ['Drinks', 120, true, '345ml can', [], []],
    ];

    private const DELIVERY_ZONES = [
        ['name' => 'Gulshan', 'fee' => 150.00, 'keywords' => ['gulshan', 'gulshan-e-iqbal']],
        ['name' => 'DHA', 'fee' => 200.00, 'keywords' => ['dha', 'defence']],
    ];

    public function key(): string
    {
        return 'restaurant_default';
    }

    public function category(): string
    {
        return 'restaurant';
    }

    public function build(): FixtureContext
    {
        $business = Business::create([
            'name' => 'Karachi Grill House',
            'slug' => 'eval-karachi-grill-'.Str::lower(Str::random(8)),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'phone' => '+920000000000',
            'currency' => 'PKR',
            'metadata' => [
                'ai_languages' => ['english' => true, 'romanUrdu' => true, 'urdu' => true],
                'ai_reply_style' => 'friendly',
                'ai_response_length' => 'balanced',
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'delivery_zones' => self::DELIVERY_ZONES,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                    'receipt_required' => true,
                    'jazzcash' => ['enabled' => true, 'account_title' => 'Karachi Grill House', 'account_number' => '03000000000'],
                ],
            ],
        ]);

        // Open around the clock so results never depend on the time the run happens.
        foreach (range(0, 6) as $day) {
            BusinessHour::create([
                'business_id' => $business->id,
                'day_of_week' => $day,
                'open_time' => '00:00:00',
                'close_time' => '23:59:00',
                'is_closed' => false,
            ]);
        }

        $catalog = ['items' => [], 'deals' => []];
        $categories = [];
        $items = [];
        $sort = 0;

        foreach (self::MENU as $name => [$categoryName, $price, $available, $ingredients, $variants, $addOns]) {
            $categories[$categoryName] ??= MenuCategory::create(['business_id' => $business->id, 'name' => $categoryName]);

            $item = MenuItem::create([
                'business_id' => $business->id,
                'category_id' => $categories[$categoryName]->id,
                'name' => $name,
                'description' => $ingredients,
                'ingredients' => $ingredients,
                'price' => $price,
                'is_available' => $available,
                'sort_order' => $sort++,
            ]);
            $items[$name] = $item;

            $variantPrices = [];
            $variantSort = 0;
            foreach ($variants as $variantName => $variantPrice) {
                MenuItemVariant::create([
                    'business_id' => $business->id,
                    'item_id' => $item->id,
                    'name' => $variantName,
                    'price_override' => $variantPrice,
                    'sort_order' => $variantSort++,
                ]);
                $variantPrices[FixtureContext::key($variantName)] = (float) $variantPrice;
            }

            $addOnPrices = [];
            foreach ($addOns as $addOnName => $addOnPrice) {
                MenuItemAddOn::create([
                    'business_id' => $business->id,
                    'item_id' => $item->id,
                    'name' => $addOnName,
                    'price' => $addOnPrice,
                    'is_available' => true,
                ]);
                $addOnPrices[FixtureContext::key($addOnName)] = (float) $addOnPrice;
            }

            $catalog['items'][FixtureContext::key($name)] = [
                'name' => $name,
                'price' => (float) $price,
                'variants' => $variantPrices,
                'add_ons' => $addOnPrices,
            ];
        }

        $deal = MenuDeal::create([
            'business_id' => $business->id,
            'group_name' => 'Family Deals',
            'name' => 'Family Feast',
            'description' => '1 Large Chicken Tikka Pizza, 2 Zinger Burgers and 4 Coke',
            'price' => 3200,
            'original_price' => 3880,
            'serves_min' => 3,
            'serves_max' => 4,
            'is_available' => true,
        ]);
        $largePizza = MenuItemVariant::where('item_id', $items['Chicken Tikka Pizza']->id)->where('name', 'Large')->first();
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $items['Chicken Tikka Pizza']->id, 'variant_id' => $largePizza?->id, 'quantity' => 1]);
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $items['Zinger Burger']->id, 'quantity' => 2]);
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $items['Coke']->id, 'quantity' => 4]);
        $catalog['deals'][FixtureContext::key('Family Feast')] = 3200.0;

        foreach ([
            ['Is your food halal?', 'Yes. All meat we serve is halal.'],
            ['Do you have parking?', 'Yes, free parking is available for dine-in guests.'],
        ] as [$question, $answer]) {
            KnowledgeFaq::create([
                'business_id' => $business->id,
                'question' => $question,
                'answer' => $answer,
                'category' => 'general',
                'is_active' => true,
            ]);
        }

        $conversation = app(ConversationService::class)->createTestConversation($business->id);

        return new FixtureContext(
            $business->fresh(),
            $conversation->fresh(),
            $catalog,
            array_merge([0.0], array_map(fn (array $z) => (float) $z['fee'], self::DELIVERY_ZONES)),
        );
    }
}
