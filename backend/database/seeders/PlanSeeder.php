<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'id' => 'plan-starter',
                'name' => 'Starter',
                'slug' => 'starter',
                'price_monthly' => 4999.00,
                'price_yearly' => 49990.00,
                'currency' => 'PKR',
                'max_staff_users' => 1,
                'description' => 'Essential ordering and WhatsApp gateway',
                'features' => [
                    'baileys_gateway' => true,
                    'meta_cloud_api' => false,
                    'ai_bot' => false,
                    'catalog_sync' => true,
                    'order_placement' => true,
                    'analytics' => false,
                    'knowledge_faqs' => false,
                    'table_ordering' => false,
                    'broadcast' => false,
                    'whatsapp_gateway' => true,
                ],
                'is_active' => true,
                'is_public' => true,
            ],
            [
                'id' => 'plan-pro',
                'name' => 'Pro',
                'slug' => 'pro',
                'price_monthly' => 12999.00,
                'price_yearly' => 129990.00,
                'currency' => 'PKR',
                'max_staff_users' => 5,
                'description' => 'Full AI automated bot, Meta Coex, and analytics',
                'features' => [
                    'baileys_gateway' => true,
                    'meta_cloud_api' => true,
                    'ai_bot' => true,
                    'catalog_sync' => true,
                    'order_placement' => true,
                    'analytics' => true,
                    'knowledge_faqs' => true,
                    'table_ordering' => false,
                    'broadcast' => false,
                    'whatsapp_gateway' => true,
                ],
                'is_active' => true,
                'is_public' => true,
            ],
            [
                'id' => 'plan-business',
                'name' => 'Business',
                'slug' => 'business',
                'price_monthly' => 24999.00,
                'price_yearly' => 249990.00,
                'currency' => 'PKR',
                'max_staff_users' => 99,
                'description' => 'Enterprise features, table ordering, and priority queue',
                'features' => [
                    'baileys_gateway' => true,
                    'meta_cloud_api' => true,
                    'ai_bot' => true,
                    'catalog_sync' => true,
                    'order_placement' => true,
                    'analytics' => true,
                    'knowledge_faqs' => true,
                    'table_ordering' => true,
                    'broadcast' => true,
                    'priority_support' => true,
                    'whatsapp_gateway' => true,
                ],
                'is_active' => true,
                'is_public' => true,
            ],
        ];

        foreach ($plans as $planData) {
            Plan::updateOrCreate(['id' => $planData['id']], $planData);
        }
    }
}
