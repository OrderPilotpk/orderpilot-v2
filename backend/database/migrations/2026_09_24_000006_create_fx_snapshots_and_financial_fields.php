<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fx_rate_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('base_currency', 3);
            $table->string('quote_currency', 3);
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                // SQLite applies numeric affinity to DECIMAL and can lose the final decimal digits.
                // Keep the canonical decimal string exact in tests/local SQLite; production uses DECIMAL.
                $table->string('rate', 30);
            } else {
                $table->decimal('rate', 24, 12);
            }
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->string('source')->default('manual');
            $table->string('source_reference')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['base_currency', 'quote_currency', 'effective_from']);
            $table->index(['base_currency', 'quote_currency', 'effective_until']);
        });

        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->foreignUuid('fx_rate_snapshot_id')->nullable()->after('pricing_error')->constrained('fx_rate_snapshots')->nullOnDelete();
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->string('provider_cost_pkr', 30)->nullable()->after('fx_rate_snapshot_id');
            } else {
                $table->decimal('provider_cost_pkr', 24, 12)->nullable()->after('fx_rate_snapshot_id');
            }
            $table->string('managed_fee_mode_snapshot')->nullable()->after('provider_cost_pkr');
            $table->decimal('managed_fee_percent_snapshot', 7, 3)->nullable()->after('managed_fee_mode_snapshot');
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->string('managed_service_fee_pkr', 30)->nullable()->after('managed_fee_percent_snapshot');
                $table->string('billable_ai_total_pkr', 30)->nullable()->after('managed_service_fee_pkr');
            } else {
                $table->decimal('managed_service_fee_pkr', 24, 12)->nullable()->after('managed_fee_percent_snapshot');
                $table->decimal('billable_ai_total_pkr', 24, 12)->nullable()->after('managed_service_fee_pkr');
            }
            $table->string('financial_status')->default('pending')->after('billable_ai_total_pkr');
            $table->json('financial_breakdown')->nullable()->after('financial_status');
            $table->timestamp('financialized_at')->nullable()->after('financial_breakdown');
            $table->text('financial_error')->nullable()->after('financialized_at');

            $table->index(['financial_status', 'created_at']);
            $table->index('fx_rate_snapshot_id');
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->dropForeign(['fx_rate_snapshot_id']);
            $table->dropIndex(['financial_status', 'created_at']);
            $table->dropIndex(['fx_rate_snapshot_id']);
            $table->dropColumn([
                'fx_rate_snapshot_id', 'provider_cost_pkr', 'managed_fee_mode_snapshot',
                'managed_fee_percent_snapshot', 'managed_service_fee_pkr', 'billable_ai_total_pkr',
                'financial_status', 'financial_breakdown', 'financialized_at', 'financial_error',
            ]);
        });

        Schema::dropIfExists('fx_rate_snapshots');
    }
};
