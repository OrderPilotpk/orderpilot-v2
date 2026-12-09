<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The applicant's recorded acceptance of a public monthly plan quote at sign-up (spec 9.6 / 11). The price is the server's
        // own quote of the version, never a client value; the client's figure was only compared with it. One row per business.
        Schema::create('business_signup_pricing_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->unique();
            $table->uuid('subscription_plan_id');
            $table->uuid('plan_version_id');
            $table->unsignedBigInteger('price_minor');
            $table->string('currency', 3);
            $table->string('terms_version', 64);
            $table->timestamp('consented_at');
            $table->string('consent_ip', 64)->nullable();
            // Filled when a SuperAdmin approves the restaurant onto a (possibly different) version.
            $table->uuid('confirmed_plan_version_id')->nullable();
            $table->boolean('reconsent_required')->default(false);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('business_signup_pricing_consents') && DB::table('business_signup_pricing_consents')->exists()) {
            throw new \RuntimeException('Refusing to roll back: recorded pricing consents exist (business_signup_pricing_consents). They are evidence of what an applicant accepted and are never dropped.');
        }
        Schema::dropIfExists('business_signup_pricing_consents');
    }
};
