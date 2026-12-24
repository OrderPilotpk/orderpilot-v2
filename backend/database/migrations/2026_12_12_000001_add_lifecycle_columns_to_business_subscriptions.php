<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly billing Phase 3 (lifecycle): facts the coverage calendar needs and the first schema could not express.
 *  - anchor_time: the local wall-clock time of the billing anchor ('HH:MM:SS' in the pinned timezone). With anchor_day it lets every
 *    period end be recomputed from the anchor, so neither the day (a 31st) nor the time of day (a DST shift) can drift.
 *  - grace_allowed: whether the grace window after a missing payment applies to this subscription. A subscription created for a
 *    restaurant that already had one is created with false, so switching between PAYG and monthly never grants free access twice (A-2).
 *  - the (subscription_id, starts_at) uniqueness now covers LIVE periods only. A reversed payment voids its period (the row is kept for
 *    the audit trail); without this a fresh payment for the same slot would collide with the voided row. Overlap of live periods stays
 *    forbidden by the database trigger and, on PostgreSQL, by the exclusion constraint.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_subscriptions', function (Blueprint $table): void {
            $table->string('anchor_time', 8)->default('00:00:00')->after('anchor_day');
            $table->boolean('grace_allowed')->default(true)->after('cancel_reason');
        });
        Schema::table('subscription_periods', function (Blueprint $table): void {
            $table->dropUnique(['subscription_id', 'starts_at']);
        });
        DB::statement('CREATE UNIQUE INDEX subscription_periods_live_start ON subscription_periods (subscription_id, starts_at) WHERE voided_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS subscription_periods_live_start');
        $duplicate = DB::table('subscription_periods')->select('subscription_id', 'starts_at')->groupBy('subscription_id', 'starts_at')->havingRaw('count(*) > 1')->exists();
        if ($duplicate) {
            throw new RuntimeException('Refusing to roll back: a voided period shares its start with a live one. The full uniqueness cannot be restored without deleting audit rows.');
        }
        Schema::table('subscription_periods', function (Blueprint $table): void {
            $table->unique(['subscription_id', 'starts_at']);
        });
        Schema::table('business_subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['anchor_time', 'grace_allowed']);
        });
    }
};
