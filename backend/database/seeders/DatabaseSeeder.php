<?php

namespace Database\Seeders;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 0. Create Super Admin User
        $superAdmin = User::create([
            'id' => (string) Str::uuid(),
            'name' => 'OrderPilot Admin',
            'email' => 'admin@orderpilot.com',
            'phone' => '+923000000000',
            'password' => Hash::make('SuperAdmin123!'),
            'is_superadmin' => true,
            'email_verified_at' => now(),
        ]);

        // 1. Create Owner User
        $owner = User::create([
            'id' => (string) Str::uuid(),
            'name' => 'Tariq Mehmood',
            'email' => 'owner@karachispice.com',
            'phone' => '+923001234567',
            'password' => Hash::make('Password123!'),
            'is_superadmin' => false,
            'email_verified_at' => now(),
        ]);

        // 2. Create Karachi Spice Grill (Restaurant)
        $business = Business::create([
            'id' => (string) Str::uuid(),
            'name' => 'The Karachi Spice Grill',
            'slug' => 'karachi-spice-grill',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'metadata' => [
                'tagline' => 'Authentic Charcoal BBQ & Karahi House',
                'delivery_fee' => 150.00,
            ],
        ]);

        // 3. Attach Owner
        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // 4. Create Business Hours
        for ($day = 0; $day <= 6; $day++) {
            BusinessHour::create([
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'day_of_week' => $day,
                'open_time' => '12:00:00',
                'close_time' => '02:00:00',
                'is_closed' => false,
            ]);
        }

        // 5. WhatsApp Connection (disconnected default)
        WhatsAppConnection::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'phone_number_id' => null,
            'display_phone_number' => null,
            'status' => 'disconnected',
            'transport' => 'baileys',
        ]);

        // 6. Menu Categories
        $catStarters = MenuCategory::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Starters & Appetizers',
            'description' => 'Crisp snacks and fresh soups',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $catBbq = MenuCategory::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Charcoal BBQ',
            'description' => 'Slow grilled skewers and platters marinated with royal spices',
            'sort_order' => 2,
            'is_active' => true,
        ]);

        $catKarahi = MenuCategory::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Karahi & Handi',
            'description' => 'Rich wok-cooked specialties prepared to order',
            'sort_order' => 3,
            'is_active' => true,
        ]);

        $catDrinks = MenuCategory::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Beverages',
            'description' => 'Fresh juices, lassis, and cold sodas',
            'sort_order' => 4,
            'is_active' => true,
        ]);

        // 7. Menu Items
        $chickenTikka = MenuItem::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'category_id' => $catBbq->id,
            'name' => 'Chicken Tikka',
            'description' => 'Juicy quarter chicken marinated in traditional tandoori spices and char-grilled.',
            'price' => 480.00,
            'is_available' => true,
            'sort_order' => 1,
        ]);

        $chickenTikka->variants()->createMany([
            ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Breast (Chest)', 'price_override' => 520.00, 'sort_order' => 1],
            ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Leg Quarter', 'price_override' => 480.00, 'sort_order' => 2],
        ]);

        $chickenTikka->addOns()->createMany([
            ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Extra Raita & Salad', 'price' => 60.00, 'is_available' => true],
            ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Garlic Naan', 'price' => 90.00, 'is_available' => true],
        ]);

        $muttonKarahi = MenuItem::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'category_id' => $catKarahi->id,
            'name' => 'Mutton Shinwari Karahi',
            'description' => 'Fresh mutton cooked with tomatoes, green chillies, and ginger in pure animal fat/butter.',
            'price' => 1800.00,
            'is_available' => true,
            'sort_order' => 1,
        ]);

        $muttonKarahi->variants()->createMany([
            ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Half KG', 'price_override' => 1800.00, 'sort_order' => 1],
            ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'name' => 'Full KG', 'price_override' => 3400.00, 'sort_order' => 2],
        ]);

        $lassi = MenuItem::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'category_id' => $catDrinks->id,
            'name' => 'Special Sweet Lassi',
            'description' => 'Thick creamy yoghurt lassi topped with fresh malai.',
            'price' => 220.00,
            'is_available' => true,
            'sort_order' => 1,
        ]);

        $zinger = MenuItem::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'category_id' => $catStarters->id,
            'name' => 'Zinger Burger',
            'description' => 'Crispy fried chicken breast fillet with iceberg and spicy mayo in sesame bun.',
            'price' => 650.00,
            'is_available' => true,
            'sort_order' => 2,
        ]);

        // 8. Seed Customers
        $customer1 = Customer::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Ahmed Khan',
            'phone' => '+923219876543',
            'email' => 'ahmed.khan@example.com',
            'notes' => 'Prefers spicy food, regular delivery customer in Clifton Block 4.',
            'total_orders' => 5,
            'total_spend' => 6450.00,
            'last_active_at' => now()->subDays(2),
        ]);

        $customer2 = Customer::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Sara Farooq',
            'phone' => '+923334445556',
            'email' => 'sara.f@example.com',
            'notes' => 'Likes extra naan, always calls for family deals.',
            'total_orders' => 2,
            'total_spend' => 3800.00,
            'last_active_at' => now()->subWeek(),
        ]);

        // 9. Seed Conversation & Message for AI Testing
        $conv = \App\Models\Conversation::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'customer_id' => $customer1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
            'last_message_preview' => 'zinger kitne ka hai?',
            'last_message_at' => now(),
        ]);

        \App\Models\Message::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'zinger kitne ka hai?',
            'status' => 'received',
            'created_at' => now(),
        ]);
    }
}
