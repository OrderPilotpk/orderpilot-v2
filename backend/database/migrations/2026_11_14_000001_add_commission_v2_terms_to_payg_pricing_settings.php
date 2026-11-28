<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 (billing contract C-3..C-5, D2): a saved PAYG terms version can be UNCAPPED and records WHICH order value it
 * charges on.
 *
 * - max_fee_minor becomes nullable: NULL means "no per-order maximum" (new terms). Existing rows keep their value.
 * - eligible_value_components (json, nullable): the order value the commission is a percentage of. Existing rows stay NULL,
 *   which is read as the original ['items', 'delivery'], so no row that was ever in force changes meaning.
 *
 * Additive: no row is rewritten. business_billing_pricing_versions (a restaurant's pinned prices) is not touched at all.
 * Rollback refuses to run once an uncapped row exists, because restoring NOT NULL would have to invent a cap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payg_pricing_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('max_fee_minor')->nullable()->change();
            $table->json('eligible_value_components')->nullable()->after('max_fee_minor');
        });
    }

    public function down(): void
    {
        if (DB::table('payg_pricing_settings')->whereNull('max_fee_minor')->exists()) {
            throw new RuntimeException('Cannot roll back: uncapped PAYG terms exist. Restoring NOT NULL would invent a per-order cap for them.');
        }

        Schema::table('payg_pricing_settings', function (Blueprint $table) {
            $table->dropColumn('eligible_value_components');
            $table->unsignedBigInteger('max_fee_minor')->nullable(false)->change();
        });
    }
};
