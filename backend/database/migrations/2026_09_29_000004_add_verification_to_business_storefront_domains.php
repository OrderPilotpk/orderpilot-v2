<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('business_storefront_domains', 'is_verified')) {
            Schema::table('business_storefront_domains', function (Blueprint $table) {
                $table->boolean('is_verified')->default(false)->after('is_active');
                $table->timestamp('verified_at')->nullable()->after('is_verified');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_storefront_domains', 'is_verified')) {
            Schema::table('business_storefront_domains', function (Blueprint $table) {
                $table->dropColumn(['is_verified', 'verified_at']);
            });
        }
    }
};
