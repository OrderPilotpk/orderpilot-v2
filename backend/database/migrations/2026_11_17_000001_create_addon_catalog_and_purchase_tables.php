<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: paid add-on FOUNDATION (contract E-5..E-9). Additive only; nothing is seeded.
 *
 * - addon_catalog_versions   append-only commercial terms of an add-on SKU: the features it covers, price (integer paisa),
 *                            renewal period, status (draft | approved | retired) and the approval reference. No SKU, price or
 *                            period is invented here: product has not approved any (contract §15.4), so the table starts empty.
 * - business_addon_purchases append-only purchase and renewal records: one row per paid period, pinned to the catalog
 *                            version, with an idempotency key and the wallet debit that paid it. An entitlement is active only
 *                            while a period covers the current time.
 *
 * Paid purchases stay disabled (COMMERCIAL_ADDON_PURCHASES_ENABLED=false). Rollback drops both tables (no other table
 * references them; wallet rows written by a purchase would remain as ordinary, reversible ledger entries).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addon_catalog_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('sku', 64);
            $table->unsignedInteger('version');
            $table->string('name', 120);
            $table->json('features');
            $table->bigInteger('price_minor')->nullable();          // integer paisa; null while not priced
            $table->char('currency', 3)->default('PKR');
            $table->unsignedSmallInteger('period_days')->nullable(); // renewal period; null while not decided
            $table->string('status', 16);                           // draft | approved | retired
            $table->timestamp('effective_from')->nullable();
            $table->string('approval_reference', 255)->nullable();
            $table->text('notes')->nullable();
            $table->uuid('recorded_by_id');
            $table->timestamp('created_at');

            $table->unique(['sku', 'version'], 'addon_catalog_sku_version_unique');
            $table->index(['sku', 'status', 'effective_from'], 'addon_catalog_sku_status_idx');
        });

        Schema::create('business_addon_purchases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('sku', 64);
            $table->foreignUuid('catalog_version_id')->constrained('addon_catalog_versions');
            $table->string('kind', 16);                             // purchase | renewal
            $table->bigInteger('amount_minor');                     // integer paisa debited
            $table->char('currency', 3);
            $table->timestamp('period_starts_at');
            $table->timestamp('period_ends_at');
            $table->string('idempotency_key', 191);
            $table->uuid('wallet_transaction_id')->nullable();
            $table->uuid('actor_id')->nullable();
            $table->timestamp('created_at');

            $table->unique(['business_id', 'idempotency_key'], 'addon_purchase_idempotency_unique');
            $table->unique(['business_id', 'sku', 'period_starts_at'], 'addon_purchase_period_unique');
            $table->index(['business_id', 'sku', 'period_ends_at'], 'addon_purchase_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_addon_purchases');
        Schema::dropIfExists('addon_catalog_versions');
    }
};
