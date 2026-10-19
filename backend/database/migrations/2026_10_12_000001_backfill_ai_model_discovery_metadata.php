<?php

use App\Domain\AI\Pricing\AiPricingCatalogSyncService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Safely synchronize official baseline catalog definitions when existing records lack approval status
        if (\App\Models\AiModel::whereNull('approval_status')->exists()) {
            app(AiPricingCatalogSyncService::class)->sync();
        }
    }

    public function down(): void
    {
        // No-op: do not discard synced models on rollback
    }
};
