<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subscription_plan_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('subscription_id');
            $table->string('from_plan_id');
            $table->uuid('from_version_id');
            $table->string('to_plan_id');
            $table->uuid('to_version_id');
            $table->timestamp('effective_at');
            $table->string('status');
            $table->string('pending_guard')->nullable();
            $table->uuid('actor_id');
            $table->string('reason', 500);
            $table->uuid('idempotency_key');
            $table->json('metadata')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['subscription_id', 'pending_guard']);
            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['status', 'effective_at']);
            $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete();
            $table->foreign('subscription_id')->references('id')->on('business_subscriptions')->restrictOnDelete();
            $table->foreign('from_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
            $table->foreign('to_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
            $table->foreign('actor_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void { Schema::dropIfExists('subscription_plan_changes'); }
};
