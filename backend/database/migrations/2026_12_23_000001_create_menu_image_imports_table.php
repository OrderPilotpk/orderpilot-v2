<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One "import menu from image" run: the pictures' hashes (for dedupe), where the pictures sit until the run ends, and the items the
 * AI read from them. The items are a proposal only: nothing reaches the menu until the owner reviews them and adds them through the
 * normal bulk import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_image_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('queued');           // queued | reading | done | failed
            $table->json('items')->nullable();
            $table->unsignedInteger('items_count')->default(0);
            $table->unsignedInteger('categories_count')->default(0);
            $table->string('error_code', 40)->nullable();               // failed: why; done: a notice such as partial_result
            $table->string('images_key', 64);                           // sha256 over the sorted picture hashes
            $table->json('image_hashes');
            $table->json('image_paths')->nullable();                    // private storage paths; null once deleted
            $table->unsignedTinyInteger('image_count')->default(0);
            $table->string('read_mode', 16)->nullable();                // stream | converse (fallback)
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
            $table->index(['business_id', 'images_key']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_image_imports');
    }
};
