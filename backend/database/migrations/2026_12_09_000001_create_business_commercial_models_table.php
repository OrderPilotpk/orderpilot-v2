<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only history of which commercial model a restaurant is on. It is EMPTY after this migration: no restaurant is
        // converted and nothing is backfilled. A restaurant with no row here is resolved from business_billing_modes exactly as
        // before (a prepaid row means PAYG, no row means legacy weekly). Rows are added only by a later, separately approved
        // phase; this phase only reads them (and the tests write them).
        Schema::create('business_commercial_models', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->unsignedInteger('sequence');
            $table->string('model', 24); // payg | monthly_subscription | legacy_weekly
            $table->timestamp('effective_from');
            $table->string('source', 32);
            $table->string('set_by_id', 64)->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'sequence']);
            $table->unique(['business_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        // Rolling this back would erase the only record that a restaurant is on the monthly model, turning it into a weekly or PAYG
        // restaurant that could then be charged. Refuse while any such row exists; nothing is dropped.
        if (Schema::hasTable('business_commercial_models') && \Illuminate\Support\Facades\DB::table('business_commercial_models')->where('model', 'monthly_subscription')->exists()) {
            throw new \RuntimeException('Refusing to roll back: monthly subscription records exist (business_commercial_models). Correct them with reversals, never by dropping the history. See commercial:monthly-rollback-check.');
        }
        Schema::dropIfExists('business_commercial_models');
    }
};
