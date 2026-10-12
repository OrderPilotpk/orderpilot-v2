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
        // 1. Add event_id and indexes to whatsapp_gateway_events
        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            if (!Schema::hasColumn('whatsapp_gateway_events', 'event_id')) {
                $table->string('event_id')->nullable()->after('id');
            }
        });

        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            // Add unique index on (business_id, event_id) where event_id is not null
            $table->index(['business_id', 'event_id'], 'wa_gateway_events_biz_event_id_idx');
            $table->index(['business_id', 'gateway_message_id'], 'wa_gateway_events_biz_gateway_msg_id_idx');
        });

        // 2. Add performance indexes to messages
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['business_id', 'client_message_id'], 'messages_biz_client_msg_id_idx');
            $table->index(['business_id', 'whatsapp_message_id'], 'messages_biz_wa_msg_id_idx');
            $table->index(['conversation_id'], 'messages_conversation_id_idx');
        });

        // 3. Add performance indexes to conversations
        Schema::table('conversations', function (Blueprint $table) {
            $table->index(['business_id', 'status'], 'conversations_biz_status_idx');
            $table->index(['business_id', 'customer_id'], 'conversations_biz_customer_idx');
            $table->index(['business_id', 'last_message_at'], 'conversations_biz_last_msg_at_idx');
        });

        // 4. Add performance index to whatsapp_connections
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->index(['session_id'], 'whatsapp_connections_session_id_idx');
            $table->index(['business_id'], 'whatsapp_connections_business_id_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            $table->dropIndex('wa_gateway_events_biz_event_id_idx');
            $table->dropIndex('wa_gateway_events_biz_gateway_msg_id_idx');
            if (Schema::hasColumn('whatsapp_gateway_events', 'event_id')) {
                $table->dropColumn('event_id');
            }
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_biz_client_msg_id_idx');
            $table->dropIndex('messages_biz_wa_msg_id_idx');
            $table->dropIndex('messages_conversation_id_idx');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_biz_status_idx');
            $table->dropIndex('conversations_biz_customer_idx');
            $table->dropIndex('conversations_biz_last_msg_at_idx');
        });

        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropIndex('whatsapp_connections_session_id_idx');
            $table->dropIndex('whatsapp_connections_business_id_idx');
        });
    }
};
