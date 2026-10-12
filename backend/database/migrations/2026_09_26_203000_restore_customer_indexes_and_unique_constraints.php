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
        Schema::table('customers', function (Blueprint $table) {
            // 1. Phone index
            if (!Schema::hasIndex('customers', 'customers_phone_index')) {
                $table->index('phone', 'customers_phone_index');
            }

            // 2. WhatsApp JID index
            if (!Schema::hasIndex('customers', 'customers_whatsapp_jid_index')) {
                $table->index('whatsapp_jid', 'customers_whatsapp_jid_index');
            }

            // 3. Unique composite constraint for (business_id, phone)
            if (!Schema::hasIndex('customers', 'customers_business_id_phone_unique')) {
                $table->unique(['business_id', 'phone'], 'customers_business_id_phone_unique');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasIndex('customers', 'customers_business_id_phone_unique')) {
                $table->dropUnique('customers_business_id_phone_unique');
            }
            if (Schema::hasIndex('customers', 'customers_whatsapp_jid_index')) {
                $table->dropIndex('customers_whatsapp_jid_index');
            }
            if (Schema::hasIndex('customers', 'customers_phone_index')) {
                $table->dropIndex('customers_phone_index');
            }
        });
    }
};
