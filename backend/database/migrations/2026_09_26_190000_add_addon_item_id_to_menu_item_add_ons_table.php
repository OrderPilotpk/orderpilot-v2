<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_item_add_ons', function (Blueprint $table) {
            $table->foreignUuid('addon_item_id')->nullable()->after('item_id')->constrained('menu_items')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('menu_item_add_ons', function (Blueprint $table) {
            $table->dropForeign(['addon_item_id']);
            $table->dropColumn('addon_item_id');
        });
    }
};
