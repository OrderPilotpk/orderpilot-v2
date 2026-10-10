<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_billing_contracts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('billing_model', 32);
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->timestamps();

            $table->index(['business_id', 'effective_from', 'effective_until'], 'billing_contracts_business_effective_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_billing_contracts');
    }
};
