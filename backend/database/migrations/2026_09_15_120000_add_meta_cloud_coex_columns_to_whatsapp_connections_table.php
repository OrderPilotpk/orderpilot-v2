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
            $table->string('meta_waba_id')->nullable()->after('transport');
            $table->string('meta_phone_number_id')->nullable()->after('meta_waba_id');
            $table->text('meta_access_token')->nullable()->after('meta_phone_number_id');
            $table->boolean('coex_enabled')->default(false)->after('meta_access_token');
            $table->string('coex_status')->nullable()->after('coex_enabled'); // linked, syncing, disconnected
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn([
                'meta_waba_id',
                'meta_phone_number_id',
                'meta_access_token',
                'coex_enabled',
                'coex_status',
            ]);
        });
    }
};
