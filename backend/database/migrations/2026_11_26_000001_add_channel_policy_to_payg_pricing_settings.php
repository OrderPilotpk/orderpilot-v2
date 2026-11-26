<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PAYG channel policy: a saved version of the global PAYG terms also records WHICH channels are charged and whether the
 * commission is calculated before or after deals and discounts.
 *
 * - billable_channels (json, nullable): list of channel keys (whatsapp_ai, web, table_qr). NULL is read as the launch
 *   behaviour ['whatsapp_ai']; an empty list means no channel is charged.
 * - discount_basis (string, nullable): 'after_discount' or 'before_discount'. NULL is read as 'after_discount'.
 *
 * Additive: no row is rewritten, so every version that was ever in force keeps its meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payg_pricing_settings', function (Blueprint $table) {
            $table->json('billable_channels')->nullable();
            $table->string('discount_basis', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payg_pricing_settings', function (Blueprint $table) {
            $table->dropColumn(['billable_channels', 'discount_basis']);
        });
    }
};
