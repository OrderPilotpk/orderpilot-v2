<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_deals', function (Blueprint $table) {
            if (!Schema::hasColumn('menu_deals', 'serves_min')) {
                $table->unsignedSmallInteger('serves_min')->nullable()->after('price');
            }
            if (!Schema::hasColumn('menu_deals', 'serves_max')) {
                $table->unsignedSmallInteger('serves_max')->nullable()->after('serves_min');
            }
            if (!Schema::hasColumn('menu_deals', 'serving_label')) {
                $table->string('serving_label')->nullable()->after('serves_max'); // e.g. "Serves 3-4 Persons"
            }
        });
    }

    public function down(): void
    {
        Schema::table('menu_deals', function (Blueprint $table) {
            if (Schema::hasColumn('menu_deals', 'serving_label')) {
                $table->dropColumn('serving_label');
            }
            if (Schema::hasColumn('menu_deals', 'serves_max')) {
                $table->dropColumn('serves_max');
            }
            if (Schema::hasColumn('menu_deals', 'serves_min')) {
                $table->dropColumn('serves_min');
            }
        });
    }
};
