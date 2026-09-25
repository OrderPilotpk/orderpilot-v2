<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->string('metering_state')->default('finalized')->after('status');
            $table->string('failure_stage')->nullable()->after('metering_state');
            $table->index(['metering_state', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->dropIndex(['metering_state', 'started_at']);
            $table->dropColumn(['metering_state', 'failure_stage']);
        });
    }
};
