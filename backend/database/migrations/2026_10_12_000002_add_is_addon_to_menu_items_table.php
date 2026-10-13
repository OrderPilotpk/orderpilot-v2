<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->boolean('is_addon')->default(false)->after('is_available');
        });

        // Safe backward-compatible backfill: mark catalog items that are attached as add-ons
        DB::table('menu_items')
            ->whereIn('id', DB::table('menu_item_add_ons')->whereNotNull('addon_item_id')->pluck('addon_item_id'))
            ->update(['is_addon' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn('is_addon');
        });
    }
};
