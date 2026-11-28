<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * list_price: the price of ONE unit of the line before a deal or sale (a deal's original price), snapshotted when the order is
 * created. NULL means no reduction was recorded (the line was sold at its normal price, or the order is older than this column).
 * The line's list total is list_price x quantity. PAYG commission uses it only when the SuperAdmin chose "before deals".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_order_items', function (Blueprint $table) {
            $table->decimal('list_price', 10, 2)->nullable()->after('unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_order_items', function (Blueprint $table) {
            $table->dropColumn('list_price');
        });
    }
};
