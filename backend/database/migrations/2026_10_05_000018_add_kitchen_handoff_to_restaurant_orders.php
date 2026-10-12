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
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->timestamp('kitchen_handed_off_at')->nullable()->after('completed_at');
            $table->foreignUuid('kitchen_handed_off_by')->nullable()->after('kitchen_handed_off_at')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->dropForeign(['kitchen_handed_off_by']);
            $table->dropColumn([
                'kitchen_handed_off_at',
                'kitchen_handed_off_by',
            ]);
        });
    }
};
