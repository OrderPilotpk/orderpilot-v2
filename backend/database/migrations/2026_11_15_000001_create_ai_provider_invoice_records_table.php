<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 (plan §5.5): the amount an AI provider actually INVOICED OrderPilot for a period, entered by a SuperAdmin from the
 * provider's bill. It is compared with OrderPilot's ESTIMATED cost (token usage × provider price catalog, per call) for the
 * same provider and period, so reports can say "estimated" and "invoiced" separately and show the difference.
 *
 * One active reconciliation per provider and period (Phase 4 review): a provider/period is a "slot" with revisions 1, 2, …;
 * revision 1 is the first record, each correction is the next revision of the SAME slot and names the row it supersedes. The
 * latest revision is the active one. (provider, period_start, period_end, revision) is unique, so two first records, or two
 * corrections of the same revision, can never both be stored; the service also refuses overlapping periods and corrections
 * that cross provider or period.
 *
 * Append-only: nothing is edited or deleted. It never touches
 * ai_provider_calls, the estimated per-call costs, or any restaurant wallet: it is an internal expense record of OrderPilot.
 * Invoices are platform-level, so they are not allocated to restaurants.
 *
 * Additive; rollback drops this table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_provider_invoice_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 40);
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->decimal('invoiced_amount_usd', 24, 12);
            $table->string('invoice_reference', 120);
            $table->text('notes')->nullable();
            $table->unsignedInteger('revision');
            $table->uuid('supersedes_id')->nullable()->unique();
            $table->string('recorded_by_id', 64);
            $table->timestamp('created_at');

            $table->unique(['provider', 'invoice_reference'], 'ai_provider_invoice_reference_unique');
            $table->unique(['provider', 'period_start', 'period_end', 'revision'], 'ai_provider_invoice_slot_revision_unique');
            $table->index(['provider', 'period_start', 'period_end'], 'ai_provider_invoice_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_provider_invoice_records');
    }
};
