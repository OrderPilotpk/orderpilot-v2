<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempts')->default(0)->after('status');
            $table->timestamp('lease_until')->nullable()->after('attempts');
            $table->uuid('claim_token')->nullable()->after('lease_until');
            $table->timestamp('processed_at')->nullable()->after('lease_until');
            $table->text('last_error')->nullable()->after('processed_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_gateway_events', function (Blueprint $table) {
            $table->dropColumn(['attempts', 'lease_until', 'claim_token', 'processed_at', 'last_error']);
        });
    }
};
