<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The daily bot budget (config agent.limits.business_daily_turns) counts a business's ai_runs since the start of its day on
 * every customer message. PostgreSQL does not index a foreign key by itself, so without this index that count would scan the
 * whole table as it grows. Adds an index only; no column or data changes.
 */
return new class extends Migration
{
    private const INDEX = 'ai_runs_business_id_created_at_index';

    public function up(): void
    {
        if (Schema::hasIndex('ai_runs', self::INDEX)) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table) {
            $table->index(['business_id', 'created_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('ai_runs', self::INDEX)) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
