<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_outbound_claims', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('connection_id');
            $table->foreignUuid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('client_message_id');
            $table->string('status')->default('pending'); // pending, sending, sent, uncertain, failed
            $table->timestamp('lease_until')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('provider_message_id')->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'connection_id', 'client_message_id'], 'wa_outbound_claims_biz_conn_client_unique');
            $table->index(['business_id', 'status'], 'wa_outbound_claims_biz_status_idx');
            $table->index(['provider_message_id'], 'wa_outbound_claims_provider_msg_id_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_outbound_claims');
    }
};
