<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone')->nullable()->change();
            $table->string('whatsapp_jid')->nullable()->after('phone')->index();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('remote_jid')->nullable()->after('customer_id')->index();
            $table->string('canonical_reply_jid')->nullable()->after('remote_jid');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('remote_jid')->nullable()->after('conversation_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['remote_jid']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['remote_jid', 'canonical_reply_jid']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_jid']);
        });
    }
};
