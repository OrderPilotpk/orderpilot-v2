<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_ai_budget_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('business_ai_budget_entries', 'idempotency_key')) {
                $table->string('idempotency_key')->nullable()->after('reference');
                $table->unique(['business_id', 'idempotency_key'], 'business_ai_budget_entries_business_idempotency_unique');
            }
        });

        Schema::table('business_ai_statement_collections', function (Blueprint $table) {
            if (! Schema::hasColumn('business_ai_statement_collections', 'idempotency_key')) {
                $table->string('idempotency_key')->nullable()->after('reference');
                $table->unique(['billing_statement_id', 'idempotency_key'], 'business_ai_statement_collections_statement_idempotency_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('business_ai_budget_entries', function (Blueprint $table) {
            if (Schema::hasColumn('business_ai_budget_entries', 'idempotency_key')) {
                $table->dropUnique('business_ai_budget_entries_business_idempotency_unique');
                $table->dropColumn('idempotency_key');
            }
        });

        Schema::table('business_ai_statement_collections', function (Blueprint $table) {
            if (Schema::hasColumn('business_ai_statement_collections', 'idempotency_key')) {
                $table->dropUnique('business_ai_statement_collections_statement_idempotency_unique');
                $table->dropColumn('idempotency_key');
            }
        });
    }
};
