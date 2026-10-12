<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('business_storefront_domains', 'is_primary')) {
            Schema::table('business_storefront_domains', function (Blueprint $table) {
                $table->boolean('is_primary')->default(false)->after('is_verified');
                $table->index(['business_id', 'is_primary', 'is_active']);
            });
        }

        // Domains created by the pre-verification implementation were already
        // authoritative. Preserve them as verified primary domains on upgrade.
        $businessIds = DB::table('business_storefront_domains')
            ->where('is_active', true)
            ->pluck('business_id')
            ->unique();

        foreach ($businessIds as $businessId) {
            $domain = DB::table('business_storefront_domains')
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if ($domain) {
                DB::table('business_storefront_domains')
                    ->where('id', $domain->id)
                    ->update(['is_verified' => true, 'is_primary' => true]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_storefront_domains', 'is_primary')) {
            Schema::table('business_storefront_domains', function (Blueprint $table) {
                $table->dropIndex(['business_id', 'is_primary', 'is_active']);
                $table->dropColumn('is_primary');
            });
        }
    }
};
