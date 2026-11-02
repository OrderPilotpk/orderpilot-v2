<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->uuid('business_id'); $table->string('plan_id'); $table->uuid('plan_version_id'); $table->string('status'); $table->string('currency', 3);
            $table->timestamp('trial_started_at')->nullable(); $table->timestamp('trial_ends_at')->nullable(); $table->timestamp('current_period_start')->nullable(); $table->timestamp('current_period_end')->nullable(); $table->unsignedTinyInteger('billing_anchor_day')->nullable(); $table->timestamp('grace_ends_at')->nullable(); $table->boolean('cancel_at_period_end')->default(false); $table->timestamp('cancelled_at')->nullable(); $table->timestamp('ended_at')->nullable(); $table->uuid('created_by')->nullable();
            // Set only for a current non-terminal subscription. This portable nullable guard enforces one current row.
            $table->string('current_guard')->nullable(); $table->timestamps();
            $table->unique(['business_id', 'current_guard']); $table->index(['business_id', 'status']);
            $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete(); $table->foreign('plan_id')->references('id')->on('plans')->restrictOnDelete(); $table->foreign('plan_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete(); $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('business_subscriptions'); }
};
