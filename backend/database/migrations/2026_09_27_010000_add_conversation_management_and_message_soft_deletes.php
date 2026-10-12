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
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('pinned_at')->nullable()->after('last_message_at');
            $table->timestamp('archived_at')->nullable()->after('pinned_at');
            $table->timestamp('blocked_at')->nullable()->after('archived_at');
            $table->string('blocked_by', 36)->nullable()->after('blocked_at');
            $table->timestamp('manually_unread_at')->nullable()->after('blocked_by');
            $table->timestamp('cleared_at')->nullable()->after('manually_unread_at');
            $table->string('cleared_by', 36)->nullable()->after('cleared_at');

            $table->index(['business_id', 'pinned_at']);
            $table->index(['business_id', 'archived_at']);
            $table->index(['business_id', 'blocked_at']);
            $table->index(['business_id', 'manually_unread_at']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->softDeletes()->after('metadata');
            $table->string('deleted_by', 36)->nullable()->after('deleted_at');

            $table->index(['conversation_id', 'deleted_at']);
            $table->index(['business_id', 'deleted_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'deleted_at']);
            $table->dropIndex(['business_id', 'deleted_at']);
            $table->dropColumn(['deleted_at', 'deleted_by']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'pinned_at']);
            $table->dropIndex(['business_id', 'archived_at']);
            $table->dropIndex(['business_id', 'blocked_at']);
            $table->dropIndex(['business_id', 'manually_unread_at']);
            $table->dropColumn([
                'pinned_at',
                'archived_at',
                'blocked_at',
                'blocked_by',
                'manually_unread_at',
                'cleared_at',
                'cleared_by',
            ]);
        });
    }
};
