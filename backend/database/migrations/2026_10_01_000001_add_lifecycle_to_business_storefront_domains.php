<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_storefront_domains', function (Blueprint $table) {
            $table->string('status', 32)->default('pending_provisioning')->after('hostname');
            $table->string('dns_target', 253)->nullable()->after('status');
            $table->string('provider', 64)->nullable()->after('dns_target');
            $table->string('provider_resource_id', 253)->nullable()->after('provider');
            $table->string('provider_connection_group_id', 253)->nullable()->after('provider_resource_id');
            $table->string('certificate_reference', 253)->nullable()->after('provider_connection_group_id');
            $table->string('domain_ownership_status', 32)->nullable()->after('certificate_reference');
            $table->string('certificate_status', 32)->nullable()->after('domain_ownership_status');
            $table->string('deployment_status', 32)->nullable()->after('certificate_status');
            $table->json('provider_metadata')->nullable()->after('deployment_status');
            $table->timestamp('last_checked_at')->nullable()->after('verified_at');
            $table->text('last_error')->nullable()->after('last_checked_at');

            $table->index(['status', 'is_active', 'is_verified'], 'bsd_lifecycle_idx');
        });

        // Backfill existing domains:
        // 1. FIRST: update originally inactive/unverified rows to pending_dns.
        DB::table('business_storefront_domains')
            ->where(function ($query) {
                $query->where('is_active', false)
                    ->orWhere('is_verified', false);
            })
            ->update([
                'status' => 'pending_dns',
                'is_active' => false,
                'is_verified' => false,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
            ]);

        // 2. THEN: update remaining originally active+verified rows to pending_revalidation.
        // Legacy records were only verified by basic CNAME string check.
        // We do NOT invent provider/certificate/deployment readiness.
        // Legacy verified+active rows are conservatively placed into 'pending_revalidation'.
        DB::table('business_storefront_domains')
            ->where('is_active', true)
            ->where('is_verified', true)
            ->update([
                'status' => 'pending_revalidation',
                'is_active' => false,
                'is_verified' => false,
                'domain_ownership_status' => 'pending',
                'certificate_status' => 'pending',
                'deployment_status' => 'pending',
            ]);
    }

    public function down(): void
    {
        Schema::table('business_storefront_domains', function (Blueprint $table) {
            $table->dropIndex('bsd_lifecycle_idx');
            $table->dropColumn([
                'status',
                'dns_target',
                'provider',
                'provider_resource_id',
                'provider_connection_group_id',
                'certificate_reference',
                'domain_ownership_status',
                'certificate_status',
                'deployment_status',
                'provider_metadata',
                'last_checked_at',
                'last_error',
            ]);
        });
    }
};
