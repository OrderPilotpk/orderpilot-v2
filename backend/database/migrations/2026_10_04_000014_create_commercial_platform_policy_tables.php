<?php

use App\Models\CommercialBillingPlatformSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_billing_platform_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedInteger('default_rate_basis_points')->nullable();
            $table->json('default_billable_sources')->nullable();
            $table->json('default_eligible_components')->nullable();
            $table->string('default_discount_treatment', 40)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->boolean('pdf_generation_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('commercial_platform_policy_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->text('reason');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->timestamp('created_at');

            $table->index(['action', 'created_at']);
        });

        // Initialize authoritative singleton with unconfigured template and config-backed payment terms
        DB::table('commercial_billing_platform_settings')->insert([
            'id' => CommercialBillingPlatformSetting::SINGLETON_ID,
            'default_rate_basis_points' => null,
            'default_billable_sources' => null,
            'default_eligible_components' => null,
            'default_discount_treatment' => null,
            'payment_terms_days' => null,
            'pdf_generation_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_platform_policy_audits');
        Schema::dropIfExists('commercial_billing_platform_settings');
    }
};
