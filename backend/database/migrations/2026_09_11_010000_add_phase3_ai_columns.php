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
        // 1. Add ai_enabled to businesses
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('ai_enabled')->default(true)->after('is_active');
        });

        // 2. Add ai_status to conversations
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('ai_status')->default('normal')->after('handling_mode'); // normal, needs_attention
        });

        // 3. Add Phase 3 tracking columns to ai_runs
        Schema::table('ai_runs', function (Blueprint $table) {
            $table->string('request_id')->nullable()->index()->after('id');
            $table->string('intent')->nullable()->after('status');
            $table->float('confidence')->nullable()->after('intent');
            $table->json('used_tools')->nullable()->after('confidence');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_runs', function (Blueprint $table) {
            $table->dropColumn(['request_id', 'intent', 'confidence', 'used_tools']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('ai_status');
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('ai_enabled');
        });
    }
};
