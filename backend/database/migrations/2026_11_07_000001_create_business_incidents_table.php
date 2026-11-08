<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per problem a restaurant is having right now (the same problem repeating only counts up).
        Schema::create('business_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->uuid('conversation_id')->nullable();
            $table->string('kind', 40);
            $table->string('summary', 255);
            $table->text('technical_detail')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_by', 20)->nullable();
            $table->timestamps();

            $table->index(['resolved_at', 'last_seen_at']);
            $table->index(['business_id', 'kind', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_incidents');
    }
};
