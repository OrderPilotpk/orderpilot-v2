<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The single approval instant that started a business's free trial (billing contract §3, D3). Written once, together with
 * trial_ends_at, by BusinessApprovalService; Business refuses any later change of either while it is set.
 *
 * Additive and nullable: existing businesses keep trial_started_at NULL (legacy; their dates are not rewritten or
 * backfilled). Rollback: `php artisan migrate:rollback --step=1` drops the column only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->timestamp('trial_started_at')->nullable()->after('trial_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('trial_started_at');
        });
    }
};
