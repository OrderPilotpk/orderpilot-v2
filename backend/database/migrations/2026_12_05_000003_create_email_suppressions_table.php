<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Addresses OrderPilot must stop writing notices to, learned from Brevo's webhook: a hard bounce, an invalid address, a blocked
 * address, a spam complaint, or an unsubscribe. One row per address (lower case). Sign-up verification and password-reset mails are
 * never held back by this list; billing and notice mails are.
 *
 * Additive only. Rollback drops the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email', 255)->unique();
            $table->string('reason', 32);              // hard_bounce | invalid_email | blocked | spam | unsubscribed
            $table->string('detail', 300)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');
    }
};
