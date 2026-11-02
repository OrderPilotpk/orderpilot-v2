<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('subscription_plan_versions', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->string('plan_id'); $table->unsignedInteger('version');
            $table->bigInteger('price_minor'); $table->string('currency', 3); $table->unsignedInteger('staff_limit'); $table->json('features_snapshot');
            $table->timestamp('effective_from'); $table->timestamp('effective_until')->nullable(); $table->uuid('created_by')->nullable(); $table->string('reason', 500); $table->timestamps();
            $table->unique(['plan_id', 'version']); $table->index(['plan_id', 'effective_from']);
            $table->foreign('plan_id')->references('id')->on('plans')->restrictOnDelete(); $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('subscription_plan_versions'); }
};
