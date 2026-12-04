<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the restaurant team last did something in a chat they took over (took it over, or sent a reply). While a chat is in human
 * mode the assistant stays silent, so a team that forgets to hand it back would leave the customer without any answer. This
 * timestamp lets the dashboard remind the team after 15 minutes and lets the system give the chat back to the assistant after 30.
 *
 * Null while the assistant is handling the chat. Additive only; no existing data changes. Rollback drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('conversations', 'human_last_activity_at')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->timestamp('human_last_activity_at')->nullable()->after('ai_status');
                $table->index(['handling_mode', 'human_last_activity_at'], 'conversations_human_idle_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('conversations', 'human_last_activity_at')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->dropIndex('conversations_human_idle_idx');
                $table->dropColumn('human_last_activity_at');
            });
        }
    }
};
