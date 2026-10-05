<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_table_service_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('table_session_id')->constrained('restaurant_table_sessions')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('status', 16)->default('requested');
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->string('reason', 32)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignUuid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['table_session_id', 'type', 'active_slot'], 'restaurant_table_service_requests_active_unique');
            $table->index(['business_id', 'status', 'requested_at'], 'restaurant_table_service_requests_staff_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_table_service_requests');
    }
};
