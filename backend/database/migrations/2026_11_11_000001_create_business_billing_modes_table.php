<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which restaurants bill through the prepaid wallet. A restaurant WITHOUT a row here is on the original weekly
        // billing, exactly as before: nothing is converted by this migration, and no existing account is touched.
        // A row is added only when a restaurant is approved as new, or when a SuperAdmin switches one that has no
        // open obligations. Rows are never changed or deleted (the move to prepaid is one-way).
        Schema::create('business_billing_modes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->unique();
            $table->string('mode', 24)->default('prepaid_payg');
            $table->string('source', 24); // new_restaurant | switched
            $table->timestamp('effective_from');
            $table->string('set_by_id', 64)->nullable();
            $table->text('reason')->nullable();
            // What was owed and pending at the moment of a switch (all zero by rule), kept as evidence.
            $table->json('readiness_snapshot')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_billing_modes');
    }
};
