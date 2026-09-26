<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('customers', 'is_test')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->boolean('is_test')->default(false)->after('total_spend');
                $table->index(['business_id', 'is_test']);
            });
        }

        if (!Schema::hasColumn('restaurant_orders', 'is_test')) {
            Schema::table('restaurant_orders', function (Blueprint $table) {
                $table->boolean('is_test')->default(false)->after('source');
                $table->index(['business_id', 'is_test']);
            });
        }

        // Deterministic backfill for proven test entities
        $testCustomerIds = DB::table('customers')
            ->where('phone', 'TEST-001')
            ->orWhere('whatsapp_jid', 'test_customer@test.local')
            ->pluck('id')
            ->toArray();

        if (!empty($testCustomerIds)) {
            DB::table('customers')
                ->whereIn('id', $testCustomerIds)
                ->update(['is_test' => true]);

            DB::table('restaurant_orders')
                ->whereIn('customer_id', $testCustomerIds)
                ->update(['is_test' => true]);
        }

        // Also mark orders from test conversations as test orders
        $testConvIds = DB::table('conversations')
            ->where('channel', 'test')
            ->orWhere('remote_jid', 'test_customer@test.local')
            ->pluck('id')
            ->toArray();

        if (!empty($testConvIds)) {
            DB::table('restaurant_orders')
                ->whereIn('conversation_id', $testConvIds)
                ->update(['is_test' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            if (Schema::hasColumn('restaurant_orders', 'is_test')) {
                $table->dropIndex(['business_id', 'is_test']);
                $table->dropColumn('is_test');
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'is_test')) {
                $table->dropIndex(['business_id', 'is_test']);
                $table->dropColumn('is_test');
            }
        });
    }
};
