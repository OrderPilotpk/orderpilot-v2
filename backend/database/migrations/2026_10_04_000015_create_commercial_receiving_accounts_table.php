<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_receiving_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('method', 40);
            $table->string('label', 100);
            $table->string('provider_name', 100)->nullable();
            $table->string('account_title', 120);
            $table->string('account_number', 50)->nullable();
            $table->string('iban', 50)->nullable();
            $table->string('raast_id', 50)->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'display_order']);
        });

        Schema::table('business_billing_statements', function (Blueprint $table): void {
            $table->json('receiving_accounts_snapshot')->nullable()->after('entry_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('business_billing_statements', function (Blueprint $table): void {
            $table->dropColumn('receiving_accounts_snapshot');
        });

        Schema::dropIfExists('commercial_receiving_accounts');
    }
};
