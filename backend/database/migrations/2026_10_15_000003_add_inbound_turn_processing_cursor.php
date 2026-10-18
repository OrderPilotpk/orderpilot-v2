<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('last_processed_inbound_sequence')->default(0);
            $table->unsignedBigInteger('processing_inbound_sequence')->nullable();
            $table->uuid('inbound_turn_claim_token')->nullable();
            $table->timestamp('inbound_turn_lease_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn([
                'last_processed_inbound_sequence',
                'processing_inbound_sequence',
                'inbound_turn_claim_token',
                'inbound_turn_lease_until',
            ]);
        });
    }
};
