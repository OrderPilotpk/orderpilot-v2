<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The SuperAdmin's prepaid pay-as-you-go terms, one immutable row per change. A change takes effect at effective_from
        // and never touches an earlier row, a wallet transaction or an order that was already priced. With no row the
        // built-in defaults apply (config commercial_billing.payg_defaults), so nothing has to be seeded.
        Schema::create('payg_pricing_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedInteger('version')->unique();
            $table->unsignedSmallInteger('commission_basis_points');
            $table->unsignedBigInteger('max_fee_minor');
            $table->unsignedBigInteger('minimum_topup_minor');
            $table->timestamp('effective_from')->index();
            $table->text('reason');
            $table->string('created_by_id', 64)->nullable();
            $table->timestamp('created_at');
        });

        // Tells apart a restaurant's pricing that follows the global PAYG terms from one a SuperAdmin set by hand.
        //   NULL            : set by hand (or a weekly-billing price): never changed by a global PAYG change
        //   'payg_trial'    : the free trial (0%): never changed by a global PAYG change
        //   'payg_global'   : follows the global terms; payg_settings_version_id says which version it was built from
        Schema::table('business_billing_pricing_versions', function (Blueprint $table) {
            $table->string('pricing_source', 24)->nullable();
            $table->uuid('payg_settings_version_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_billing_pricing_versions', function (Blueprint $table) {
            $table->dropColumn(['pricing_source', 'payg_settings_version_id']);
        });
        Schema::dropIfExists('payg_pricing_settings');
    }
};
