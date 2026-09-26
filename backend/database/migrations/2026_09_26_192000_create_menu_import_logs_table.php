<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_import_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('idempotency_key');
            $table->json('created_item_ids');
            $table->integer('items_count')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'menu_import_logs_biz_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_import_logs');
    }
};
