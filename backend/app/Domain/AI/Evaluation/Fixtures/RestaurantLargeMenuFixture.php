<?php

namespace App\Domain\AI\Evaluation\Fixtures;

use App\Domain\AI\Evaluation\Contracts\EvaluationFixture;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Services\ConversationService;
use Illuminate\Support\Str;

/**
 * Fictional restaurant with a menu of realistic size (about 190 items in 18 categories, Roman Urdu and Urdu
 * script names, sizes, add-ons, several look-alike dishes, some unavailable items and eight deals). The
 * default fixture has nine items, which hides every problem a real menu causes: tool results over the size
 * limit, look-alike names and long category lists. All names and numbers are synthetic.
 */
class RestaurantLargeMenuFixture implements EvaluationFixture
{
    private const DELIVERY_ZONES = [
        ['name' => 'Latifabad', 'fee' => 100.00, 'keywords' => ['latifabad']],
        ['name' => 'Qasimabad', 'fee' => 150.00, 'keywords' => ['qasimabad']],
    ];

    /** category => [dish => price]; a dish ending in "*" is unavailable. */
    private const DISHES = [
        'Karahi' => ['Chicken Karahi' => 1600, 'Mutton Karahi' => 2400, 'Beef Karahi' => 2200, 'White Karahi' => 1700, 'Namkeen Karahi' => 1800, 'Peshawari Karahi' => 2000, 'Makhni Karahi' => 1750, 'Lahori Karahi*' => 1900, 'Chicken Handi' => 1500, 'Mutton Handi' => 2300],
        'BBQ' => ['Chicken Tikka' => 450, 'Chicken Boti' => 500, 'Beef Seekh Kabab' => 520, 'Mutton Seekh Kabab' => 650, 'Malai Boti' => 600, 'Reshmi Kabab' => 580, 'Behari Kabab' => 620, 'Gola Kabab' => 540, 'Chicken Leg Piece' => 380, 'Chicken Chest Piece' => 420, 'Mutton Chops' => 1400, 'Fish Tikka*' => 1200],
        'Biryani and Rice' => ['Chicken Biryani' => 450, 'Mutton Biryani' => 750, 'Beef Biryani' => 600, 'Sindhi Biryani' => 520, 'Bombay Biryani' => 480, 'Chicken Pulao' => 400, 'Mutton Pulao' => 700, 'Yakhni Pulao' => 420, 'Egg Fried Rice' => 350, 'Chicken Fried Rice' => 450, 'Plain Rice' => 200, 'Zeera Rice' => 250],
        'Nihari and Haleem' => ['Beef Nihari' => 900, 'Mutton Nihari' => 1300, 'Nalli Nihari' => 1500, 'Chicken Haleem' => 450, 'Beef Haleem' => 550, 'Paya' => 800, 'Chicken Korma' => 1300, 'Mutton Korma' => 1900, 'Aloo Gosht' => 1100, 'Daal Gosht' => 1000],
        'Burgers' => ['Zinger Burger' => 550, 'Beef Smash Burger' => 750, 'Chicken Cheese Burger' => 600, 'Double Zinger Burger' => 800, 'Crispy Chicken Burger' => 520, 'Aloo Tikki Burger' => 300, 'Fish Burger' => 650, 'Mushroom Swiss Burger' => 850, 'BBQ Beef Burger' => 780, 'Jalapeno Burger' => 620],
        'Pizza' => ['Chicken Tikka Pizza' => 900, 'Fajita Pizza' => 950, 'Cheese Lovers Pizza' => 850, 'Pepperoni Pizza' => 1000, 'Veggie Pizza' => 800, 'Malai Boti Pizza' => 1050, 'BBQ Chicken Pizza' => 980, 'Afghani Pizza' => 1100, 'Crown Crust Pizza' => 1250, 'Supreme Pizza' => 1150],
        'Pasta' => ['Chicken Alfredo Pasta' => 800, 'Creamy Tikka Pasta' => 780, 'Penne Arrabbiata' => 700, 'Lasagna' => 950, 'Macaroni Cheese' => 650, 'Spaghetti Bolognese' => 850, 'Baked Pasta' => 900],
        'Chinese' => ['Chicken Manchurian' => 1100, 'Chicken Chowmein' => 750, 'Vegetable Chowmein' => 650, 'Sweet and Sour Chicken' => 1150, 'Chicken Shashlik' => 1200, 'Hot and Sour Soup' => 450, 'Chicken Corn Soup' => 420, 'Egg Drop Soup' => 400, 'Dynamite Prawns*' => 1800, 'Fried Wontons' => 500],
        'Sandwiches and Rolls' => ['Club Sandwich' => 650, 'Chicken Tikka Roll' => 400, 'Beef Seekh Roll' => 420, 'Zinger Paratha Roll' => 450, 'Malai Boti Roll' => 480, 'Anda Shami Burger' => 250, 'Chicken Shawarma' => 350, 'Beef Shawarma' => 400, 'Grilled Sandwich' => 500, 'Paneer Wrap' => 450],
        'Breakfast' => ['Halwa Puri' => 450, 'Aloo Paratha' => 250, 'Qeema Paratha' => 350, 'Anda Paratha' => 300, 'Chana Puri' => 350, 'Omelette' => 220, 'Fried Egg' => 150, 'Lassi Glass' => 200, 'Doodh Patti Chai' => 120, 'Kashmiri Chai' => 200],
        'Roti and Naan' => ['Roti' => 30, 'Tandoori Naan' => 50, 'Garlic Naan' => 120, 'Butter Naan' => 90, 'Roghni Naan' => 100, 'Khameeri Roti' => 40, 'Paratha' => 80, 'Lachha Paratha' => 100, 'Cheese Naan' => 180],
        'Sides' => ['Fries' => 250, 'Masala Fries' => 300, 'Chicken Nuggets' => 450, 'Onion Rings' => 350, 'Garlic Bread' => 400, 'Coleslaw' => 150, 'Raita' => 80, 'Salad' => 120, 'Hummus and Pita' => 500, 'Chicken Wings' => 650],
        'Soups' => ['Chicken Soup' => 380, 'Mushroom Soup' => 420, 'Tomato Soup' => 350, 'Daal Soup' => 300, 'Yakhni Soup' => 400, 'Paya Soup' => 550],
        'Desserts' => ['Gulab Jamun' => 250, 'Kheer' => 220, 'Gajar Ka Halwa' => 300, 'Kulfi' => 200, 'Falooda' => 350, 'Ras Malai' => 320, 'Brownie' => 400, 'Chocolate Lava Cake' => 450, 'Ice Cream Scoop' => 180, 'Rabri' => 280],
        'Cold Drinks' => ['Coke' => 120, 'Sprite' => 120, 'Fanta' => 120, 'Pepsi' => 120, 'Mineral Water' => 80, 'Mint Margarita' => 300, 'Fresh Lime' => 180, 'Lemonade' => 220, 'Orange Juice' => 280, 'Mango Shake' => 350, 'Banana Shake' => 330, 'Oreo Shake' => 400, 'Rooh Afza' => 150, 'Sugarcane Juice' => 200],
        'Hot Drinks' => ['Green Tea' => 100, 'Cappuccino' => 350, 'Latte' => 380, 'Hot Chocolate' => 400, 'Espresso' => 280],
        'Family Platters' => ['BBQ Platter' => 3200, 'Mixed Grill Platter' => 3800, 'Karahi Platter' => 3500, 'Kabab Platter' => 2900],
        'Kids Menu' => ['Kids Nuggets Meal' => 600, 'Kids Burger Meal' => 650, 'Kids Pasta' => 550, 'Kids Pizza' => 600],
    ];

    /** Dishes that come in sizes, and the size names. */
    private const SIZED = [
        'Chicken Karahi' => ['Half' => 1600, 'Full' => 2900],
        'Mutton Karahi' => ['Half' => 2400, 'Full' => 4500],
        'Chicken Biryani' => ['Single' => 450, 'Double' => 800],
        'Chicken Tikka Pizza' => ['Small' => 900, 'Medium' => 1400, 'Large' => 1900],
        'Fajita Pizza' => ['Small' => 950, 'Medium' => 1450, 'Large' => 1950],
        'Fries' => ['Regular' => 250, 'Large' => 350],
        'Lassi Glass' => ['Sweet' => 200, 'Salted' => 200],
    ];

    private const ADD_ONS = [
        'Zinger Burger' => ['Extra Cheese' => 80, 'Jalapenos' => 50],
        'Chicken Tikka Pizza' => ['Extra Cheese' => 150],
        'Chicken Biryani' => ['Extra Raita' => 60],
    ];

    public function key(): string
    {
        return 'restaurant_large';
    }

    public function category(): string
    {
        return 'restaurant';
    }

    public function build(): FixtureContext
    {
        $business = Business::create([
            'name' => 'Hyderabad Dastarkhwan',
            'slug' => 'eval-dastarkhwan-'.Str::lower(Str::random(8)),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'phone' => '+920000000001',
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
                    'jazzcash' => ['enabled' => true, 'account_title' => 'Hyderabad Dastarkhwan', 'account_number' => '03000000001'],
                ],
            ],
        ]);

        foreach (range(0, 6) as $day) {
            BusinessHour::create(['business_id' => $business->id, 'day_of_week' => $day, 'open_time' => '00:00:00', 'close_time' => '23:59:00', 'is_closed' => false]);
        }

        $catalog = ['items' => [], 'deals' => []];
        $items = [];
        $sort = 0;
        foreach (self::DISHES as $categoryName => $dishes) {
            $category = MenuCategory::create(['business_id' => $business->id, 'name' => $categoryName]);
            foreach ($dishes as $dish => $price) {
                $available = ! str_ends_with($dish, '*');
                $name = rtrim($dish, '*');
                $item = MenuItem::create([
                    'business_id' => $business->id,
                    'category_id' => $category->id,
                    'name' => $name,
                    'description' => $name.' prepared fresh in our kitchen with our house spices.',
                    'ingredients' => 'House spices, fresh ingredients',
                    'price' => $price,
                    'is_available' => $available,
                    'sort_order' => $sort++,
                ]);
                $items[$name] = $item;

                $variantPrices = [];
                foreach (self::SIZED[$name] ?? [] as $variantName => $variantPrice) {
                    MenuItemVariant::create(['business_id' => $business->id, 'item_id' => $item->id, 'name' => $variantName, 'price_override' => $variantPrice, 'sort_order' => count($variantPrices)]);
                    $variantPrices[FixtureContext::key($variantName)] = (float) $variantPrice;
                }
                $addOnPrices = [];
                foreach (self::ADD_ONS[$name] ?? [] as $addOnName => $addOnPrice) {
                    MenuItemAddOn::create(['business_id' => $business->id, 'item_id' => $item->id, 'name' => $addOnName, 'price' => $addOnPrice, 'is_available' => true]);
                    $addOnPrices[FixtureContext::key($addOnName)] = (float) $addOnPrice;
                }
                $catalog['items'][FixtureContext::key($name)] = ['name' => $name, 'price' => (float) $price, 'variants' => $variantPrices, 'add_ons' => $addOnPrices];
            }
        }

        $deals = [
            ['Family Feast', 'Family Deals', 3200, ['Chicken Biryani' => 2, 'Chicken Tikka' => 1, 'Coke' => 4]],
            ['Karahi Night', 'Family Deals', 3900, ['Chicken Karahi' => 1, 'Garlic Naan' => 4, 'Raita' => 1]],
            ['Burger Duo', 'Combo Deals', 1500, ['Zinger Burger' => 2, 'Fries' => 1, 'Coke' => 2]],
            ['Student Meal', 'Combo Deals', 650, ['Chicken Biryani' => 1, 'Coke' => 1]],
            ['BBQ Box', 'Family Deals', 2800, ['Chicken Boti' => 1, 'Beef Seekh Kabab' => 1, 'Roti' => 4]],
            ['Pizza Party', 'Family Deals', 3300, ['Chicken Tikka Pizza' => 2, 'Fries' => 1, 'Coke' => 4]],
            ['Breakfast Combo', 'Combo Deals', 700, ['Halwa Puri' => 1, 'Doodh Patti Chai' => 1]],
            ['Kids Party', 'Combo Deals', 2400, ['Kids Nuggets Meal' => 2, 'Kids Pizza' => 1]],
        ];
        foreach ($deals as [$dealName, $group, $dealPrice, $dealItems]) {
            $deal = MenuDeal::create(['business_id' => $business->id, 'group_name' => $group, 'name' => $dealName, 'description' => $dealName.' for sharing', 'price' => $dealPrice, 'original_price' => $dealPrice + 400, 'serves_min' => 2, 'serves_max' => 4, 'is_available' => true]);
            foreach ($dealItems as $dealItem => $quantity) {
                MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $items[$dealItem]->id, 'quantity' => $quantity]);
            }
            $catalog['deals'][FixtureContext::key($dealName)] = (float) $dealPrice;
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
