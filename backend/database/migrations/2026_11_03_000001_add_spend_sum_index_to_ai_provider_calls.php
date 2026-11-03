<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI balance check sums one business's calculated calls (optionally inside a billing cycle). This index lets the
 * database answer that without reading every call of the business.
 */
return new class extends Migration
{
    private const INDEX = 'aipc_business_financial_started_idx';

    public function up(): void
    {
        if (Schema::hasIndex('ai_provider_calls', self::INDEX)) {
            return;
        }

        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->index(['business_id', 'financial_status', 'started_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('ai_provider_calls', self::INDEX)) {
            return;
        }

        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
