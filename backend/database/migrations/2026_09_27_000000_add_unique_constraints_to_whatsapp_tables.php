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
        // 1. Upgrade event_id index to UNIQUE on whatsapp_gateway_events
        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            $table->dropIndex('wa_gateway_events_biz_event_id_idx');
            $table->unique(['business_id', 'event_id'], 'wa_gateway_events_biz_event_id_unique');
        });

        // 2. Upgrade client_message_id index to UNIQUE on messages
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_biz_client_msg_id_idx');
            $table->unique(['business_id', 'client_message_id'], 'messages_biz_client_msg_id_unique');
        });

        // 3. Add UNIQUE constraints on Meta WABA ID and Phone Number ID on whatsapp_connections
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->unique('meta_waba_id', 'whatsapp_connections_meta_waba_id_unique');
            $table->unique('meta_phone_number_id', 'whatsapp_connections_meta_phone_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropUnique('whatsapp_connections_meta_waba_id_unique');
            $table->dropUnique('whatsapp_connections_meta_phone_id_unique');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique('messages_biz_client_msg_id_unique');
            $table->index(['business_id', 'client_message_id'], 'messages_biz_client_msg_id_idx');
        });

        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            $table->dropUnique('wa_gateway_events_biz_event_id_unique');
            $table->index(['business_id', 'event_id'], 'wa_gateway_events_biz_event_id_idx');
        });
    }
};
