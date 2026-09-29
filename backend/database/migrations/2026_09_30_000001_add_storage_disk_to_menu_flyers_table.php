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
        if (Schema::hasTable('menu_flyers') && !Schema::hasColumn('menu_flyers', 'storage_disk')) {
            Schema::table('menu_flyers', function (Blueprint $table) {
                $table->string('storage_disk')->nullable()->after('business_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('menu_flyers') && Schema::hasColumn('menu_flyers', 'storage_disk')) {
            Schema::table('menu_flyers', function (Blueprint $table) {
                $table->dropColumn('storage_disk');
            });
        }
    }
};
