<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A restaurant's ask to move to a plan that unlocks a feature. It has NO financial or access effect: a SuperAdmin decides; approving it
        // schedules the existing plan change (effective at a renewal boundary, priced and consented as usual).
        Schema::create('subscription_upgrade_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('feature_key', 64);
            $table->uuid('requested_plan_id');
            $table->uuid('requested_plan_version_id');
            $table->unsignedBigInteger('accepted_price_minor');   // the monthly price the owner saw and asked for: the customer's consent, checked again at approval
            $table->string('status', 16)->default('pending');   // pending | approved | declined | withdrawn
            $table->string('note', 500)->nullable();
            $table->uuid('requested_by')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('scheduled_effective_start')->nullable();   // when an approved move takes effect (the scheduled plan change)
            $table->timestamps();

            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->index(['business_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_upgrade_requests');
    }
};
