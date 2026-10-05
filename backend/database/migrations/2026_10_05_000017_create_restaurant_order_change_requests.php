<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_order_change_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('table_session_id')->constrained('restaurant_table_sessions')->cascadeOnDelete();
            $table->foreignUuid('restaurant_order_id')->constrained('restaurant_orders')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('status', 16)->default('requested');
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->string('reason_code', 32)->nullable();
            $table->string('customer_note', 300)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignUuid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rejection_reason', 300)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 300)->nullable();
            $table->timestamps();
            $table->unique(['restaurant_order_id', 'active_slot'], 'restaurant_order_change_requests_active_unique');
            $table->index(['business_id', 'status', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_order_change_requests');
    }
};
