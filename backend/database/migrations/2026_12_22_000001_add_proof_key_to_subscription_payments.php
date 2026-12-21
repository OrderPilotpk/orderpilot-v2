<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QA-BILL-1: one payment screenshot (SHA-256 of the file) backs one subscription payment, the same rule wallet top-ups already apply with
 * `wallet_topups.proof_key`. `proof_key` holds the hash while the payment holds the proof (pending, verified, reversed) and is cleared when
 * the payment is rejected, so a rejected proof can be submitted again. A unique index makes two concurrent claims of one file impossible
 * inside this table; the cross-table check (wallet top-ups) runs under the `payment-proof:` advisory lock (ReferenceClaimLock::acquireProof).
 *
 * Backfill: only the EARLIEST non-rejected payment of each hash gets the key, so rows that already reuse a proof (the defect) never make
 * this migration fail; the later duplicates keep a null key and SuperAdmin sees them flagged (`proof_reused`) in the payment review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table): void {
            $table->string('proof_key', 64)->nullable()->unique();
            $table->index('proof_sha256');
        });

        $seen = [];
        DB::table('subscription_payments')->whereNotNull('proof_sha256')->where('status', '<>', 'rejected')
            ->orderBy('submitted_at')->orderBy('id')->select(['id', 'proof_sha256'])
            ->each(function (object $row) use (&$seen): void {
                if (isset($seen[$row->proof_sha256])) {
                    return;
                }
                $seen[$row->proof_sha256] = true;
                DB::table('subscription_payments')->where('id', $row->id)->update(['proof_key' => $row->proof_sha256]);
            });
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table): void {
            $table->dropUnique(['proof_key']);
            $table->dropIndex(['proof_sha256']);
            $table->dropColumn('proof_key');
        });
    }
};
