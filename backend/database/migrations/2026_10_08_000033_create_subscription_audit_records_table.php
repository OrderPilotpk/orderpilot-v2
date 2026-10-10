<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('subscription_audit_records', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->uuid('business_id'); $table->uuid('business_subscription_id')->nullable(); $table->string('event_type'); $table->uuid('actor_id')->nullable(); $table->json('old_values')->nullable(); $table->json('new_values')->nullable(); $table->json('metadata')->nullable(); $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete(); $table->foreign('business_subscription_id')->references('id')->on('business_subscriptions')->restrictOnDelete(); $table->foreign('actor_id')->references('id')->on('users')->nullOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('subscription_audit_records'); }
};
