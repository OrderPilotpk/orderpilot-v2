<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One PKR wallet per restaurant. Amounts are minor units (paisa), like every other commercial billing table.
        // balance = verified credits - settled debits (+/- explicit reversals); reserved = funds held for open orders.
        Schema::create('business_wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->unique();
            $table->string('currency', 3)->default('PKR');
            $table->bigInteger('balance_minor')->default(0);
            $table->bigInteger('reserved_minor')->default(0);
            $table->timestamps();
        });

        // Funds held for one order while it is open: active -> settled (the real fee is debited) or released.
        Schema::create('wallet_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->uuid('wallet_id')->index();
            $table->string('source_type', 40);
            $table->string('source_id', 64);
            // The amount currently held. It changes only through a recorded adjustment (see WalletService::resize).
            $table->bigInteger('amount_minor');
            $table->bigInteger('settled_amount_minor')->nullable();
            // The pricing version fixed when the order was accepted. The fee of the order is calculated with it
            // from acceptance to settlement, whatever pricing changes in between.
            $table->uuid('pricing_version_id')->nullable()->index();
            $table->unsignedInteger('revision')->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamp('reserved_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            // An order can hold funds only once.
            $table->unique(['business_id', 'source_type', 'source_id'], 'wallet_reservations_source_unique');
        });

        // The immutable ledger. Every row records its effect on the balance and on the reserved funds, and the
        // resulting totals, so the wallet can always be re-derived and audited from these rows alone.
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->uuid('wallet_id');
            $table->string('type', 24); // credit, reservation, reservation_adjustment, release, debit, reversal
            $table->bigInteger('amount_minor');
            $table->bigInteger('balance_delta_minor');
            $table->bigInteger('reserved_delta_minor');
            $table->bigInteger('balance_after_minor');
            $table->bigInteger('reserved_after_minor');
            $table->string('currency', 3)->default('PKR');
            $table->string('source_type', 40);
            $table->string('source_id', 64);
            $table->uuid('reservation_id')->nullable()->index();
            $table->unsignedInteger('revision')->default(0);
            $table->uuid('reverses_transaction_id')->nullable();
            $table->string('idempotency_key', 160);
            $table->text('reason')->nullable();
            $table->string('actor_type', 20)->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');

            $table->unique(['business_id', 'idempotency_key'], 'wallet_tx_idempotency_unique');
            // Backstops that hold even if two callers use different idempotency keys: one credit, one debit,
            // one reservation, one release and one reversal per source (and one adjustment per hold revision),
            // and a transaction is reversed only once.
            $table->unique(['business_id', 'type', 'source_type', 'source_id', 'revision'], 'wallet_tx_source_unique');
            $table->unique('reverses_transaction_id', 'wallet_tx_reverses_unique');
            $table->index(['wallet_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallet_reservations');
        Schema::dropIfExists('business_wallets');
    }
};
