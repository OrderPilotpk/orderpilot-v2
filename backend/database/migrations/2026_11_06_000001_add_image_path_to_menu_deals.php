<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_deals', function (Blueprint $table) {
            // A picture the restaurant uploaded for the deal (kept in our storage), shown on the web menu.
            $table->string('image_path')->nullable();
            $table->string('image_disk', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('menu_deals', function (Blueprint $table) {
            $table->dropColumn(['image_path', 'image_disk']);
        });
    }
};
