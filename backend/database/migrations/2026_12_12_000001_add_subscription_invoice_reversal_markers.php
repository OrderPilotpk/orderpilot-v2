<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly billing Phase 3 (invoices): recorded markers for a payment reversal. An issued invoice stays immutable (the guard triggers of
 * 2026_12_11_000002 list the immutable columns explicitly, and these are not among them). They record WHY a paid invoice is no longer
 * backed by money: the reversed payment, when, and, when the invoice could not simply reopen, the open invoice that replaced it.
 * See docs/billing/SUBSCRIPTION_INVOICES.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->timestamp('reversed_at')->nullable();
            $table->uuid('reversed_payment_id')->nullable();
            $table->uuid('replaced_by_invoice_id')->nullable();
            $table->index('replaced_by_invoice_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('subscription_invoices') && DB::table('subscription_invoices')->whereNotNull('reversed_at')->exists()) {
            throw new RuntimeException('Refusing to roll back: invoices carry payment reversal markers. Keep the record of the reversal.');
        }
        Schema::table('subscription_invoices', function (Blueprint $table): void {
            $table->dropIndex(['replaced_by_invoice_id']);
            $table->dropColumn(['reversed_at', 'reversed_payment_id', 'replaced_by_invoice_id']);
        });
    }
};
