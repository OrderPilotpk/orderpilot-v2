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
        Schema::table('menu_items', function (Blueprint $table) {
            $table->json('aliases')->nullable()->after('sort_order');
            $table->json('ingredients')->nullable()->after('aliases');
            $table->string('spice_level', 50)->nullable()->after('ingredients');
            $table->string('dietary_type', 50)->nullable()->after('spice_level');
            $table->string('serving_size', 100)->nullable()->after('dietary_type');
            $table->integer('prep_time_minutes')->nullable()->after('serving_size');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn([
                'aliases',
                'ingredients',
                'spice_level',
                'dietary_type',
                'serving_size',
                'prep_time_minutes',
            ]);
        });
    }
};
