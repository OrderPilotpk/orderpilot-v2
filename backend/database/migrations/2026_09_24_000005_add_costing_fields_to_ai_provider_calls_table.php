<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->decimal('provider_cost_usd', 24, 12)->nullable()->after('total_tokens');
            $table->string('cost_status')->default('pending')->after('provider_cost_usd');
            $table->json('cost_breakdown')->nullable()->after('cost_status');
            $table->timestamp('priced_at')->nullable()->after('cost_breakdown');
            $table->text('pricing_error')->nullable()->after('priced_at');
            $table->index(['cost_status', 'created_at']);
            $table->index('pricing_version_id');
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->dropIndex(['cost_status', 'created_at']);
            $table->dropIndex(['pricing_version_id']);
            $table->dropColumn(['provider_cost_usd', 'cost_status', 'cost_breakdown', 'priced_at', 'pricing_error']);
        });
    }
};
