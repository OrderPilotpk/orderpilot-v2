<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_table_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('table_number', 16);
            $table->foreignUuid('primary_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('status', 16)->default('active');
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->string('session_token_hash', 64);
            $table->text('encrypted_session_token');
            $table->timestamp('opened_at');
            $table->timestamp('last_activity_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'table_number', 'active_slot'], 'restaurant_table_sessions_active_unique');
            $table->index(['business_id', 'table_number', 'status'], 'restaurant_table_sessions_lookup_index');
        });

        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->foreignUuid('table_session_id')
                ->nullable()
                ->after('table_number')
                ->constrained('restaurant_table_sessions')
                ->nullOnDelete();
            $table->index('table_session_id', 'restaurant_orders_table_session_index');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->dropForeign(['table_session_id']);
            $table->dropIndex('restaurant_orders_table_session_index');
            $table->dropColumn('table_session_id');
        });

        Schema::dropIfExists('restaurant_table_sessions');
    }
};
