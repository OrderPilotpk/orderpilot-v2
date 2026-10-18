<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Non-destructive pre-flight duplicate audit
        $duplicates = DB::table('messages')
            ->whereNotNull('whatsapp_message_id')
            ->select('business_id', 'whatsapp_message_id', DB::raw('count(*) as count'))
            ->groupBy('business_id', 'whatsapp_message_id')
            ->havingRaw('count(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new \RuntimeException(
                "Cannot apply unique constraint: Found {$duplicates->count()} duplicate WhatsApp message ID groups. Resolve duplicates before migrating."
            );
        }

        // 2. Upgrade non-unique index to compound unique constraint on (business_id, whatsapp_message_id)
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_biz_wa_msg_id_idx');
            $table->unique(['business_id', 'whatsapp_message_id'], 'messages_biz_wa_msg_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique('messages_biz_wa_msg_id_unique');
            $table->index(['business_id', 'whatsapp_message_id'], 'messages_biz_wa_msg_id_idx');
        });
    }
};
