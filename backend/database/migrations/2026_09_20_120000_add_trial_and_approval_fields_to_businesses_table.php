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
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('approval_status')->default('approved')->after('is_active');
            $table->string('requested_plan')->default('trial')->after('approval_status');
            $table->timestamp('trial_ends_at')->nullable()->after('requested_plan');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['approval_status', 'requested_plan', 'trial_ends_at']);
        });
    }
};
