<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per restaurant per business-local day: the atomic counter behind the per-plan `ai_daily_runs` limit.
        // Written only for restaurants whose plan carries that limit; empty otherwise. Nothing financial lives here.
        Schema::create('ai_daily_usage_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->date('local_date');
            $table->unsignedInteger('runs')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'local_date']);
        });
    }

    public function down(): void
    {
        // Operational counters only (no money, no entitlement history): safe to drop.
        Schema::dropIfExists('ai_daily_usage_counters');
    }
};
