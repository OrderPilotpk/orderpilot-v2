<?php

// TEMPORARY: synthetic storefront content for the design screenshots, in the disposable database only.
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (app()->environment() !== 'pgsql.testing' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test') {
    fwrite(STDERR, "Refusing outside the disposable PostgreSQL environment.\n");
    exit(2);
}
$business = Business::where('name', 'E2E Paid Kitchen')->firstOrFail();
$menu = [
    'Karahi and handi' => [
        ['Chicken Karahi', 'Wok-cooked with tomato, green chilli and ginger.', [['Half', 1250], ['Full', 2300]], [['Extra naan', 60], ['Raita', 80]]],
        ['Mutton Karahi', 'Slow-cooked on the bone.', [['Half', 1900], ['Full', 3600]], [['Extra naan', 60], ['Raita', 80]]],
        ['Chicken Handi', 'Creamy, mildly spiced.', [['Half', 1300], ['Full', 2400]], []],
        ['Daal Fry', 'Tempered yellow lentils.', [], []],
    ],
    'Rice and biryani' => [
        ['Chicken Biryani', 'Fragrant rice with spiced chicken.', [['Single', 450], ['Double', 850]], [['Raita', 80], ['Salad', 60]]],
        ['Beef Pulao', 'Yakhni pulao with kachumber.', [], [['Raita', 80]]],
        ['Plain Rice', '', [], []],
        ['Zeera Rice', 'Cumin-tempered basmati.', [], []],
    ],
    'Bread, sides and drinks' => [
        ['Tandoori Naan', '', [], []],
        ['Garlic Naan', 'Butter and fresh garlic.', [], []],
        ['Mint Raita', '', [], []],
        ['Fresh Lime Soda', 'Sweet, salty or mixed.', [['Regular', 180], ['Large', 260]], []],
        ['Kheer', 'Rice pudding with pistachios.', [], []],
        ['Mineral Water', '500 ml', [], []],
    ],
];
$prices = ['Chicken Karahi' => 1250, 'Mutton Karahi' => 1900, 'Chicken Handi' => 1300, 'Daal Fry' => 520, 'Chicken Biryani' => 450, 'Beef Pulao' => 520, 'Plain Rice' => 220, 'Zeera Rice' => 260, 'Tandoori Naan' => 40, 'Garlic Naan' => 90, 'Mint Raita' => 80, 'Fresh Lime Soda' => 180, 'Kheer' => 250, 'Mineral Water' => 70];
$sort = 0;
foreach ($menu as $categoryName => $items) {
    $category = MenuCategory::create(['business_id' => $business->id, 'name' => $categoryName, 'sort_order' => ++$sort, 'is_active' => true]);
    foreach ($items as $i => [$name, $description, $variants, $addons]) {
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => $name, 'description' => $description, 'price' => $prices[$name], 'is_available' => true, 'sort_order' => $i + 1]);
        foreach ($variants as $v => [$variantName, $price]) {
            MenuItemVariant::create(['business_id' => $business->id, 'item_id' => $item->id, 'name' => $variantName, 'price_override' => $price, 'sort_order' => $v + 1]);
        }
        foreach ($addons as [$addonName, $price]) {
            MenuItemAddOn::create(['business_id' => $business->id, 'item_id' => $item->id, 'name' => $addonName, 'price' => $price, 'is_available' => true]);
        }
    }
}
// Open all day, every day, so the throwaway checkout can place an order at any hour.
foreach (range(0, 6) as $day) {
    BusinessHour::updateOrCreate(['business_id' => $business->id, 'day_of_week' => $day], ['open_time' => '00:00', 'close_time' => '23:59', 'is_closed' => false]);
}
echo $business->slug."\n";
