<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeFaq;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Support\Str;

class SampleDataSeederService
{
    /**
     * Populate realistic operational sample data for a restaurant business.
     */
    public function seedRestaurantBusiness(Business $business): void
    {
        // 1. Menu Categories & Items (if empty)
        if ($business->menuCategories()->count() === 0) {
            $catStarters = MenuCategory::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Starters & Sides',
                'description' => 'Crisp snacks, loaded fries, and appetizers',
                'sort_order' => 1,
                'is_active' => true,
            ]);

            $catBurgers = MenuCategory::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Burgers & Fast Food',
                'description' => 'Charcoal smash burgers and crispy zinger specials',
                'sort_order' => 2,
                'is_active' => true,
            ]);

            $catBbq = MenuCategory::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Charcoal BBQ',
                'description' => 'Grilled skewers, tikkas and platters marinated in royal spices',
                'sort_order' => 3,
                'is_active' => true,
            ]);

            $catKarahi = MenuCategory::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Karahi & Curries',
                'description' => 'Wok-cooked fresh mutton and chicken specialties',
                'sort_order' => 4,
                'is_active' => true,
            ]);

            $catDrinks = MenuCategory::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Beverages & Desserts',
                'description' => 'Chilled drinks, mint margaritas, lassi, and cakes',
                'sort_order' => 5,
                'is_active' => true,
            ]);

            // Items for Burgers
            $smashBurger = MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catBurgers->id,
                'name' => 'Classic Smash Beef Burger',
                'description' => 'Prime beef smashed patty with melted cheddar, caramelized onions & secret sauce on brioche bun.',
                'price' => 850.00,
                'image_url' => 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd?w=400&auto=format&fit=crop&q=80',
                'is_available' => true,
                'sort_order' => 1,
            ]);
            $smashBurger->variants()->createMany([
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Single Patty (150g)', 'price_override' => 850.00, 'sort_order' => 1],
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Double Patty (300g)', 'price_override' => 1200.00, 'sort_order' => 2],
            ]);
            $smashBurger->addOns()->createMany([
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Extra Melted Cheddar', 'price' => 120.00, 'is_available' => true],
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Jalapeno Slices', 'price' => 60.00, 'is_available' => true],
            ]);

            $zinger = MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catBurgers->id,
                'name' => 'Crispy Double Cheese Zinger',
                'description' => 'Golden fried spicy chicken breast fillet with double cheese, iceberg and garlic mayo.',
                'price' => 690.00,
                'image_url' => 'https://images.unsplash.com/photo-1625813506062-0aeb1d7a094b?w=400&auto=format&fit=crop&q=80',
                'is_available' => true,
                'sort_order' => 2,
            ]);

            // Items for Starters
            $loadedFries = MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catStarters->id,
                'name' => 'Cheesy Jalapeno Loaded Fries',
                'description' => 'Crispy potato fries smothered in hot cheddar cheese sauce and chopped jalapenos.',
                'price' => 470.00,
                'image_url' => 'https://images.unsplash.com/photo-1586190848861-99aa4a171e90?w=400&auto=format&fit=crop&q=80',
                'is_available' => true,
                'sort_order' => 1,
            ]);

            // Items for BBQ
            $tikka = MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catBbq->id,
                'name' => 'Chicken Tikka Quarter',
                'description' => 'Juicy quarter chicken marinated in traditional tandoori spices and char-grilled.',
                'price' => 480.00,
                'image_url' => 'https://images.unsplash.com/photo-1599488615731-7e5c2823ff28?w=400&auto=format&fit=crop&q=80',
                'is_available' => true,
                'sort_order' => 1,
            ]);
            $tikka->variants()->createMany([
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Breast (Chest)', 'price_override' => 520.00, 'sort_order' => 1],
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Leg Quarter', 'price_override' => 480.00, 'sort_order' => 2],
            ]);
            $tikka->addOns()->createMany([
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Extra Raita & Salad', 'price' => 60.00, 'is_available' => true],
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Garlic Naan', 'price' => 90.00, 'is_available' => true],
            ]);

            // Items for Karahi
            $karahi = MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catKarahi->id,
                'name' => 'Mutton Shinwari Karahi',
                'description' => 'Fresh mutton cooked with tomatoes, green chillies, and ginger in pure animal fat/butter.',
                'price' => 1800.00,
                'image_url' => 'https://images.unsplash.com/photo-1603894584373-5ac82b2ae398?w=400&auto=format&fit=crop&q=80',
                'is_available' => true,
                'sort_order' => 1,
            ]);
            $karahi->variants()->createMany([
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Half KG', 'price_override' => 1800.00, 'sort_order' => 1],
                ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Full KG', 'price_override' => 3400.00, 'sort_order' => 2],
            ]);

            // Items for Beverages
            MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catDrinks->id,
                'name' => 'Mint Margarita',
                'description' => 'Refreshing blend of fresh mint, crushed ice, lemon, and soda.',
                'price' => 250.00,
                'is_available' => true,
                'sort_order' => 1,
            ]);

            MenuItem::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'category_id' => $catDrinks->id,
                'name' => 'Special Sweet Lassi',
                'description' => 'Thick creamy yoghurt lassi topped with fresh malai.',
                'price' => 220.00,
                'is_available' => true,
                'sort_order' => 2,
            ]);
        }

        // 2. Knowledge FAQs (if empty)
        if (KnowledgeFaq::where('business_id', $business->id)->count() === 0) {
            $faqs = [
                [
                    'category' => 'Delivery',
                    'question' => 'Aap kin kin areas me delivery karte hain?',
                    'answer' => 'Hum Qasimabad, Latifabad (all units 1 to 12), Saddar, Cantt, Autobahn Road, aur Citizen Colony me doorstep delivery offer karte hain.',
                ],
                [
                    'category' => 'Timing',
                    'question' => 'Restaurant ki opening aur closing timing kya hai?',
                    'answer' => 'Hum rozana dopahar 12:00 PM se raat 2:00 AM tak open rehte hain. WhatsApp pe hamara AI assistant 24/7 orders aur inquiries handle karta hai.',
                ],
                [
                    'category' => 'Payment',
                    'question' => 'Payment ke kya tareeqe available hain?',
                    'answer' => 'Hum Cash on Delivery (COD), JazzCash, Easypaisa, aur online Bank Transfer accept karte hain. Order confirm karte waqt aap apna pasandeeda payment option select kar sakte hain.',
                ],
                [
                    'category' => 'Dietary',
                    'question' => 'Kya aapka tamam food 100% Halal hai?',
                    'answer' => 'Ji bilkul! Hamara tamam chicken aur mutton 100% certified Halal hai aur rozana fresh kitchen me prepare kiya jata hai.',
                ],
                [
                    'category' => 'Orders',
                    'question' => 'Delivery me aam tor par kitna time lagta hai?',
                    'answer' => 'Order place hone ke baad preparation aur delivery me aam tor par 30 se 45 minute lagte hain. Rush hours me thora waqt zyada lag sakta hai.',
                ],
                [
                    'category' => 'Orders',
                    'question' => 'Order cancel ya tabdeel kaise kiya ja sakta hai?',
                    'answer' => 'Order place karne ke agle 5 minute ke andar WhatsApp chat pe batayein taake kitchen me preparation shuru hone se pehle changes ki ja sakein.',
                ],
                [
                    'category' => 'Bulk & Parties',
                    'question' => 'Kya catering ya party ke bulk orders par discount milta hai?',
                    'answer' => 'Ji haan! Family gatherings aur events ke liye special package deals aur free delivery available hai. WhatsApp par hamari team se rabta karein.',
                ],
            ];

            foreach ($faqs as $faq) {
                KnowledgeFaq::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $business->id,
                    'question' => $faq['question'],
                    'answer' => $faq['answer'],
                    'category' => $faq['category'],
                    'is_active' => true,
                ]);
            }
        }

        // 3. Customers (if empty)
        if ($business->customers()->count() === 0) {
            $c1 = Customer::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Bilawal Memon',
                'phone' => '+923012345678',
                'email' => 'bilawal.memon@example.com',
                'address' => 'House 42, Block B, Qasimabad',
                'area' => 'Qasimabad',
                'notes' => 'Regular customer, prefers spicy food.',
                'total_orders' => 4,
                'total_spend' => 4500.00,
                'last_active_at' => now()->subHours(2),
            ]);

            $c2 = Customer::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Ayesha Khan',
                'phone' => '+923334567891',
                'email' => 'ayesha.k@example.com',
                'address' => 'Flat 304, Green Heights, Autobahn Road',
                'area' => 'Autobahn Road',
                'notes' => 'Always pays via Easypaisa.',
                'total_orders' => 2,
                'total_spend' => 2800.00,
                'last_active_at' => now()->subDay(),
            ]);

            $c3 = Customer::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'name' => 'Hamza Shaikh',
                'phone' => '+923128765432',
                'email' => 'hamza.shaikh@example.com',
                'address' => 'House 18-A, Street 4, Latifabad Unit 7',
                'area' => 'Latifabad Unit 7',
                'notes' => 'COD delivery.',
                'total_orders' => 1,
                'total_spend' => 1850.00,
                'last_active_at' => now()->subDays(3),
            ]);
        } else {
            $c1 = $business->customers()->first();
            $c2 = $business->customers()->skip(1)->first() ?? $c1;
            $c3 = $business->customers()->skip(2)->first() ?? $c1;
        }

        // 4. Sample Orders across stages (if orders count is 0)
        if (RestaurantOrder::where('business_id', $business->id)->count() === 0) {
            $items = MenuItem::where('business_id', $business->id)->get();
            $itemSmash = $items->firstWhere('name', 'Classic Smash Beef Burger') ?? $items->first();
            $itemZinger = $items->firstWhere('name', 'Crispy Double Cheese Zinger') ?? $items->first();
            $itemFries = $items->firstWhere('name', 'Cheesy Jalapeno Loaded Fries') ?? $items->first();
            $itemTikka = $items->firstWhere('name', 'Chicken Tikka Quarter') ?? $items->first();
            $itemKarahi = $items->firstWhere('name', 'Mutton Shinwari Karahi') ?? $items->first();

            // Order 1: New Order
            $ord1 = RestaurantOrder::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'order_number' => 'OP-1001',
                'customer_id' => $c1->id,
                'status' => 'new',
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42, Block B, Qasimabad',
                'area' => 'Qasimabad',
                'subtotal' => 1320.00,
                'delivery_fee' => 150.00,
                'discount' => 0.00,
                'total' => 1470.00,
                'payment_method' => 'cod',
                'payment_status' => 'pending',
                'source' => 'whatsapp_ai',
                'notes' => 'Please bring change for 5,000 note. Ring bell twice.',
                'placed_at' => now()->subMinutes(5),
            ]);
            if ($itemSmash) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord1->id,
                    'menu_item_id' => $itemSmash->id,
                    'item_name_snapshot' => $itemSmash->name,
                    'unit_price' => 850.00,
                    'quantity' => 1,
                    'variant_name_snapshot' => 'Single Patty (150g)',
                    'line_total' => 850.00,
                ]);
            }
            if ($itemFries) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord1->id,
                    'menu_item_id' => $itemFries->id,
                    'item_name_snapshot' => $itemFries->name,
                    'unit_price' => 470.00,
                    'quantity' => 1,
                    'line_total' => 470.00,
                ]);
            }

            // Order 2: Confirmed Order
            $ord2 = RestaurantOrder::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'order_number' => 'OP-1002',
                'customer_id' => $c2->id,
                'status' => 'confirmed',
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 304, Green Heights, Autobahn Road',
                'area' => 'Autobahn Road',
                'subtotal' => 1380.00,
                'delivery_fee' => 150.00,
                'discount' => 0.00,
                'total' => 1530.00,
                'payment_method' => 'easypaisa',
                'payment_status' => 'paid',
                'source' => 'whatsapp_ai',
                'notes' => 'Extra tissue papers please.',
                'placed_at' => now()->subMinutes(20),
            ]);
            if ($itemZinger) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord2->id,
                    'menu_item_id' => $itemZinger->id,
                    'item_name_snapshot' => $itemZinger->name,
                    'unit_price' => 690.00,
                    'quantity' => 2,
                    'line_total' => 1380.00,
                ]);
            }

            // Order 3: Preparing Order
            $ord3 = RestaurantOrder::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'order_number' => 'OP-1003',
                'customer_id' => $c3->id,
                'status' => 'preparing',
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 18-A, Street 4, Latifabad Unit 7',
                'area' => 'Latifabad Unit 7',
                'subtotal' => 1000.00,
                'delivery_fee' => 150.00,
                'discount' => 0.00,
                'total' => 1150.00,
                'payment_method' => 'cod',
                'payment_status' => 'pending',
                'source' => 'whatsapp_ai',
                'notes' => 'Keep tikka spicy.',
                'placed_at' => now()->subMinutes(35),
            ]);
            if ($itemTikka) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord3->id,
                    'menu_item_id' => $itemTikka->id,
                    'item_name_snapshot' => $itemTikka->name,
                    'unit_price' => 520.00,
                    'quantity' => 1,
                    'variant_name_snapshot' => 'Breast (Chest)',
                    'line_total' => 520.00,
                ]);
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord3->id,
                    'menu_item_id' => $itemTikka->id,
                    'item_name_snapshot' => $itemTikka->name,
                    'unit_price' => 480.00,
                    'quantity' => 1,
                    'variant_name_snapshot' => 'Leg Quarter',
                    'line_total' => 480.00,
                ]);
            }

            // Order 4: Ready Order
            $ord4 = RestaurantOrder::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'order_number' => 'OP-1004',
                'customer_id' => $c1->id,
                'status' => 'ready',
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42, Block B, Qasimabad',
                'area' => 'Qasimabad',
                'subtotal' => 1800.00,
                'delivery_fee' => 150.00,
                'discount' => 0.00,
                'total' => 1950.00,
                'payment_method' => 'jazzcash',
                'payment_status' => 'paid',
                'source' => 'whatsapp_ai',
                'placed_at' => now()->subHours(1),
            ]);
            if ($itemKarahi) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord4->id,
                    'menu_item_id' => $itemKarahi->id,
                    'item_name_snapshot' => $itemKarahi->name,
                    'unit_price' => 1800.00,
                    'quantity' => 1,
                    'variant_name_snapshot' => 'Half KG',
                    'line_total' => 1800.00,
                ]);
            }

            // Order 5: Completed Order
            $ord5 = RestaurantOrder::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'order_number' => 'OP-1005',
                'customer_id' => $c2->id,
                'status' => 'completed',
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 304, Green Heights, Autobahn Road',
                'area' => 'Autobahn Road',
                'subtotal' => 2040.00,
                'delivery_fee' => 150.00,
                'discount' => 0.00,
                'total' => 2190.00,
                'payment_method' => 'cod',
                'payment_status' => 'paid',
                'source' => 'whatsapp_ai',
                'placed_at' => now()->subHours(3),
                'completed_at' => now()->subHours(2),
            ]);
            if ($itemSmash) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord5->id,
                    'menu_item_id' => $itemSmash->id,
                    'item_name_snapshot' => $itemSmash->name,
                    'unit_price' => 1200.00,
                    'quantity' => 1,
                    'variant_name_snapshot' => 'Double Patty (300g)',
                    'line_total' => 1200.00,
                ]);
            }
            if ($itemZinger) {
                RestaurantOrderItem::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_order_id' => $ord5->id,
                    'menu_item_id' => $itemZinger->id,
                    'item_name_snapshot' => $itemZinger->name,
                    'unit_price' => 690.00,
                    'quantity' => 1,
                    'line_total' => 690.00,
                ]);
            }
        }

        // 5. WhatsApp Conversations & Messages (if empty)
        if (Conversation::where('business_id', $business->id)->count() === 0 && isset($c1)) {
            $conv = Conversation::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'customer_id' => $c1->id,
                'channel' => 'whatsapp',
                'handling_mode' => 'ai',
                'ai_status' => 'active',
                'last_message_preview' => 'Salam! 1 Classic Smash Double Patty kardo please.',
                'last_message_at' => now()->subMinutes(6),
            ]);

            Message::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'conversation_id' => $conv->id,
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => 'Salam! Menu send karein aur deal batayein.',
                'status' => 'received',
                'created_at' => now()->subMinutes(10),
            ]);

            Message::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'conversation_id' => $conv->id,
                'direction' => 'outbound',
                'sender_type' => 'ai',
                'content' => "Walaikum Assalam {$c1->name}! Hamara best-selling item Classic Smash Beef Burger (PKR 850) aur Crispy Double Cheese Zinger (PKR 690) hain. Saath me Cheesy Loaded Fries (PKR 470) available hain. Aap kya order karna chahein ge?",
                'status' => 'sent',
                'created_at' => now()->subMinutes(9),
            ]);

            Message::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'conversation_id' => $conv->id,
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => 'Salam! 1 Classic Smash Double Patty kardo please.',
                'status' => 'received',
                'created_at' => now()->subMinutes(6),
            ]);
        }
    }
}
