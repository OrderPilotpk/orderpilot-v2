<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            // A picture the restaurant uploaded (kept in our storage). image_url stays for pictures entered as a link
            // before uploads existed; while image_path is set, the dish uses the uploaded picture.
            $table->string('image_path')->nullable();
            $table->string('image_disk', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn(['image_path', 'image_disk']);
        });
    }
};
