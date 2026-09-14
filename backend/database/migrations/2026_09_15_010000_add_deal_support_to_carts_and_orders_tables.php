<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->uuid('menu_item_id')->nullable()->change();
            $table->foreignUuid('menu_deal_id')
                ->nullable()
                ->after('menu_item_id')
                ->constrained('menu_deals')
                ->nullOnDelete();
            $table->json('deal_snapshot')
                ->nullable()
                ->after('add_ons_snapshot');
        });

        Schema::table('restaurant_order_items', function (Blueprint $table) {
            $table->foreignUuid('menu_deal_id')
                ->nullable()
                ->after('menu_item_id')
                ->constrained('menu_deals')
                ->nullOnDelete();
            $table->json('deal_snapshot')
                ->nullable()
                ->after('add_ons_snapshot');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('restaurant_order_items', function (Blueprint $table) {
            $table->dropForeign(['menu_deal_id']);
            $table->dropColumn(['menu_deal_id', 'deal_snapshot']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropForeign(['menu_deal_id']);
            $table->dropColumn(['menu_deal_id', 'deal_snapshot']);
            $table->uuid('menu_item_id')->nullable(false)->change();
        });
    }
};
