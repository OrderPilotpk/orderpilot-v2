<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The commercial model in force when the order was created. Nullable and NOT backfilled: existing orders stay NULL and are
        // resolved from their own financial records (OrderCommercialModelResolver). A nullable column without a default is a
        // metadata-only change on PostgreSQL (no table rewrite). Written once at creation and never changed.
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->string('commercial_model', 24)->nullable();
        });
    }

    public function down(): void
    {
        // Dropping the pin would make monthly orders resolve from the restaurant's current model and could charge them.
        if (Schema::hasColumn('restaurant_orders', 'commercial_model') && \Illuminate\Support\Facades\DB::table('restaurant_orders')->where('commercial_model', 'monthly_subscription')->exists()) {
            throw new \RuntimeException('Refusing to roll back: orders pinned to the monthly model exist. See commercial:monthly-rollback-check.');
        }
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->dropColumn('commercial_model');
        });
    }
};
