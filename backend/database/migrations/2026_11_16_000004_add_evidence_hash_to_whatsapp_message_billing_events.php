<?php

use App\Models\WhatsAppMessageBillingEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5 review: keep RICHER evidence from a later signed event with the same status, without double counting.
 *
 * PR #101 kept one row per (business, message, status): the first delivery won, so a later same-status event carrying
 * pricing or a recipient the first one lacked was dropped. Now the unique key also includes an evidence fingerprint
 * (sha256 of the canonical signed evidence fields). Identical retries still collapse into one row; a variant with new
 * evidence becomes a further immutable row. Rows are still never updated. Counting is per message (the ledger), so a
 * variant never counts a message twice.
 *
 * Existing rows are fingerprinted in place (deterministic, no data changed). Also adds an index on received_at for the
 * evidence-coverage lookup and pruning.
 *
 * Rollback deletes all but the first-received row of each (business, message, status) — the #101 semantics — and
 * restores the #101 unique key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_message_billing_events', function (Blueprint $table) {
            $table->char('evidence_hash', 64)->nullable()->after('capture_version');
        });

        DB::table('whatsapp_message_billing_events')->whereNull('evidence_hash')->orderBy('id')
            ->chunkById(1000, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('whatsapp_message_billing_events')->where('id', $row->id)
                        ->update(['evidence_hash' => WhatsAppMessageBillingEvent::evidenceHash((array) $row)]);
                }
            });

        Schema::table('whatsapp_message_billing_events', function (Blueprint $table) {
            $table->dropUnique('wa_billing_events_msg_status_unique');
            $table->unique(['business_id', 'provider_message_id', 'status', 'evidence_hash'], 'wa_billing_events_msg_status_evidence_unique');
            $table->index('received_at', 'wa_billing_events_received_idx');
        });
    }

    public function down(): void
    {
        $seen = [];
        $extra = [];
        foreach (DB::table('whatsapp_message_billing_events')->orderBy('received_at')->orderBy('id')->cursor() as $row) {
            $key = $row->business_id.'|'.$row->provider_message_id.'|'.$row->status;
            if (isset($seen[$key])) {
                $extra[] = $row->id;
            }
            $seen[$key] = true;
        }
        foreach (array_chunk($extra, 500) as $ids) {
            DB::table('whatsapp_message_billing_events')->whereIn('id', $ids)->delete();
        }

        Schema::table('whatsapp_message_billing_events', function (Blueprint $table) {
            $table->dropIndex('wa_billing_events_received_idx');
            $table->dropUnique('wa_billing_events_msg_status_evidence_unique');
            $table->unique(['business_id', 'provider_message_id', 'status'], 'wa_billing_events_msg_status_unique');
            $table->dropColumn('evidence_hash');
        });
    }
};
