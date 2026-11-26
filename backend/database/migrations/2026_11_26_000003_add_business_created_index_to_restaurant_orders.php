<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The orders list and its dashboard polling filter by business and sort by newest first; without this index PostgreSQL
 * scans and sorts every order of the business. Adds an index only; no column or data changes.
 */
return new class extends Migration
{
    private const INDEX = 'restaurant_orders_business_id_created_at_index';

    public function up(): void
    {
        if (Schema::hasIndex('restaurant_orders', self::INDEX)) {
            return;
        }

        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->index(['business_id', 'created_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('restaurant_orders', self::INDEX)) {
            return;
        }

        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
