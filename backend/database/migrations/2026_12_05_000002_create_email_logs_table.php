<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One line per e-mail OrderPilot sent or failed to send, so SuperAdmin can answer "did the owner get the verification mail?" without
 * reading server logs. It keeps the address, the subject, which mail it was and whether it left. NO body, no link, no code: a
 * verification link or a reset code is a login credential and is never stored here. Lines older than the retention period (90 days)
 * are pruned daily.
 *
 * Additive only. Rollback drops the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('mailable', 120);
            $table->string('to_email', 255);
            $table->string('subject', 255)->nullable();
            $table->string('status', 12);          // sent | failed
            $table->string('message_id', 255)->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('created_at');

            $table->index(['created_at'], 'email_logs_created_idx');
            $table->index(['to_email', 'created_at'], 'email_logs_to_idx');
            $table->index(['status', 'created_at'], 'email_logs_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
    }
};
