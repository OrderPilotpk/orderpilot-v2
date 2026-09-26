<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_item_add_ons', function (Blueprint $table) {
            $table->unique(['item_id', 'addon_item_id'], 'menu_item_add_ons_item_addon_unique');
        });
    }

    public function down(): void
    {
        Schema::table('menu_item_add_ons', function (Blueprint $table) {
            $table->dropUnique('menu_item_add_ons_item_addon_unique');
        });
    }
};
