<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5 (contract M-3): WHO Meta bills for a WhatsApp business phone number, as append-only, effective-dated records set by
 * a SuperAdmin:
 *   restaurant_direct  the restaurant's own WABA/payment method is billed by Meta (usual for Embedded Signup / coexistence):
 *                      OrderPilot shows usage and estimates only, never a cost of its own, never a charge
 *   orderpilot         Meta (or a BSP) bills OrderPilot for this number: its estimated Meta cost is an OrderPilot expense
 *   unknown            not established
 * A number with no record is "unknown". Unknown fails closed: it is never treated as an OrderPilot expense and never charged.
 * Nothing here charges anyone; Meta pass-through needs a separately approved billing policy.
 *
 * Additive; rollback drops this table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_number_billing_owners', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('phone_number_id', 64);
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('owner', 24);
            $table->timestamp('effective_from');
            $table->text('reason');
            $table->string('set_by_id', 64);
            $table->timestamp('created_at');

            $table->unique(['phone_number_id', 'effective_from'], 'wa_number_owner_effective_unique');
            $table->index(['business_id', 'phone_number_id'], 'wa_number_owner_business_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_number_billing_owners');
    }
};
