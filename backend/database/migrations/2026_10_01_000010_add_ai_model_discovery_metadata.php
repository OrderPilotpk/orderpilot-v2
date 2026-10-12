<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('ai_models', function (Blueprint $table) {
            $table->string('approval_status', 30)->nullable()->after('status');
            $table->boolean('is_preview')->nullable()->after('approval_status');
            $table->boolean('is_internal')->nullable()->after('is_preview');
            $table->boolean('fallback_only')->nullable()->after('is_internal');
            $table->boolean('runtime_compatible')->nullable()->after('fallback_only');
            $table->boolean('business_selectable')->nullable()->after('runtime_compatible');
            $table->timestamp('discovered_at')->nullable()->after('business_selectable');
            $table->index(['provider', 'approval_status', 'status']);
        });
    }
    public function down(): void { Schema::table('ai_models', function (Blueprint $table) { $table->dropIndex(['ai_models_provider_approval_status_status_index']); $table->dropColumn(['approval_status','is_preview','is_internal','fallback_only','runtime_compatible','business_selectable','discovered_at']); }); }
};
