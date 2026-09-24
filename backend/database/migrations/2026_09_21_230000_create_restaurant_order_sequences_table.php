<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_order_sequences', function (Blueprint $table) {
            $table->foreignUuid('business_id')->primary()->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('next_number')->default(1);
        });

        foreach (DB::table('businesses')->pluck('id') as $businessId) {
            $nextNumber = 1;

            foreach (DB::table('restaurant_orders')
                ->where('business_id', $businessId)
                ->pluck('order_number') as $orderNumber) {
                if (preg_match('/^OP-(\d+)$/', (string) $orderNumber, $matches)) {
                    $nextNumber = max($nextNumber, ((int) $matches[1]) + 1);
                }
            }

            DB::table('restaurant_order_sequences')->insert([
                'business_id' => $businessId,
                'next_number' => $nextNumber,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_order_sequences');
    }
};
