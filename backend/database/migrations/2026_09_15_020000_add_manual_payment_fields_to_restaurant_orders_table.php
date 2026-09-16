<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->string('payment_receipt_path')->nullable()->after('payment_status');
            $table->string('payment_reference')->nullable()->after('payment_receipt_path');
            $table->timestamp('payment_verified_at')->nullable()->after('payment_reference');
            $table->foreignUuid('payment_verified_by')->nullable()->after('payment_verified_at')->constrained('users')->nullOnDelete();
            $table->timestamp('payment_rejected_at')->nullable()->after('payment_verified_by');
            $table->text('payment_rejection_reason')->nullable()->after('payment_rejected_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('restaurant_orders', function (Blueprint $table) {
            $table->dropForeign(['payment_verified_by']);
            $table->dropColumn([
                'payment_receipt_path',
                'payment_reference',
                'payment_verified_at',
                'payment_verified_by',
                'payment_rejected_at',
                'payment_rejection_reason',
            ]);
        });
    }
};
