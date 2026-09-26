<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_deal_items', function (Blueprint $table) {
            $table->foreignUuid('variant_id')->nullable()->after('menu_item_id')->constrained('menu_item_variants')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('menu_deal_items', function (Blueprint $table) {
            $table->dropForeign(['variant_id']);
            $table->dropColumn('variant_id');
        });
    }
};
