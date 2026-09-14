<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_deals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('group_name')->default('Special Deals');
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->decimal('original_price', 10, 2)->nullable();
            $table->boolean('is_available')->default(true);
            $table->json('ai_aliases')->nullable();
            $table->timestamps();

            $table->foreign('business_id')
                ->references('id')
                ->on('businesses')
                ->onDelete('cascade');

            $table->index(['business_id', 'group_name']);
        });

        Schema::create('menu_deal_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('menu_deal_id');
            $table->uuid('menu_item_id');
            $table->integer('quantity')->default(1);
            $table->string('special_instructions')->nullable();
            $table->timestamps();

            $table->foreign('menu_deal_id')
                ->references('id')
                ->on('menu_deals')
                ->onDelete('cascade');

            $table->foreign('menu_item_id')
                ->references('id')
                ->on('menu_items')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_deal_items');
        Schema::dropIfExists('menu_deals');
    }
};
