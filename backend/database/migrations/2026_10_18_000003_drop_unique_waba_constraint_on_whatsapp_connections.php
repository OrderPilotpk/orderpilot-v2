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
            $table->dropUnique('whatsapp_connections_meta_waba_id_unique');
            $table->index('meta_waba_id', 'whatsapp_connections_meta_waba_id_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropIndex('whatsapp_connections_meta_waba_id_index');
            $table->unique('meta_waba_id', 'whatsapp_connections_meta_waba_id_unique');
        });
    }
};
