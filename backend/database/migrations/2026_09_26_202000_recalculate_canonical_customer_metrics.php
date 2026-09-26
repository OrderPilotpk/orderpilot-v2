<?php

use App\Domain\Restaurant\Services\CustomerMetricsService;
use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Additive, idempotent customer metric recalculation based on canonical definitions
        Customer::query()->chunk(100, function ($customers) {
            foreach ($customers as $customer) {
                CustomerMetricsService::recalculate($customer);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No-op: Canonical metrics recalculation does not destroy data
    }
};
