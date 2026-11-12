<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: Meta prices a delivered message by the RECIPIENT's market (country), which the capture-only table of PR #101 did
 * not keep (it stores only a keyed hash of the recipient). This keeps the international calling code only (e.g. "92"):
 * enough to look up a rate, not enough to identify anyone. Nullable: rows captured before this, or with an unrecognised
 * number, have none and their cost stays "unresolved market" rather than guessed.
 *
 * Additive; rollback drops the column only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_message_billing_events', function (Blueprint $table) {
            $table->string('recipient_country_code', 4)->nullable()->after('recipient_hash');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_message_billing_events', function (Blueprint $table) {
            $table->dropColumn('recipient_country_code');
        });
    }
};
