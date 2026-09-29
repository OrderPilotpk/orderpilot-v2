<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_deal_items', function (Blueprint $table) {
            $table->dropForeign(['menu_item_id']);
        });

        Schema::table('menu_deal_items', function (Blueprint $table) {
            $table->foreign('menu_item_id')
                ->references('id')
                ->on('menu_items')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('menu_deal_items', function (Blueprint $table) {
            $table->dropForeign(['menu_item_id']);
        });

        Schema::table('menu_deal_items', function (Blueprint $table) {
            $table->foreign('menu_item_id')
                ->references('id')
                ->on('menu_items')
                ->cascadeOnDelete();
        });
    }
};
