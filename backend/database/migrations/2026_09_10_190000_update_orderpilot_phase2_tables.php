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
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->string('session_id')->nullable()->after('business_id')->index();
            $table->text('qr_code')->nullable()->after('transport');
            $table->timestamp('connected_at')->nullable()->after('last_connected_at');
            $table->timestamp('disconnected_at')->nullable()->after('connected_at');
            $table->timestamp('last_seen_at')->nullable()->after('disconnected_at');
            $table->text('last_error')->nullable()->after('last_seen_at');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('handling_mode')->default('ai')->after('status'); // ai, human
            $table->text('last_message_preview')->nullable()->after('unread_count');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('whatsapp_message_id')->nullable()->after('conversation_id')->index();
            $table->string('client_message_id')->nullable()->after('whatsapp_message_id')->index();
            $table->string('status')->default('sent')->after('message_type'); // queued, sent, delivered, read, failed, received
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_message_id', 'client_message_id', 'status']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['handling_mode', 'last_message_preview']);
        });

        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn([
                'session_id',
                'qr_code',
                'connected_at',
                'disconnected_at',
                'last_seen_at',
                'last_error',
            ]);
        });
    }
};
