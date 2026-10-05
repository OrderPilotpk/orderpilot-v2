<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_table_sessions', function (Blueprint $table) {
            $table->timestamp('settled_at')->nullable()->after('closed_at');
            $table->foreignUuid('settled_by')->nullable()->after('settled_at')->constrained('users')->nullOnDelete();
            $table->foreignUuid('closed_by')->nullable()->after('settled_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_table_sessions', function (Blueprint $table) {
            $table->dropForeign(['settled_by']);
            $table->dropForeign(['closed_by']);
            $table->dropColumn(['settled_at', 'settled_by', 'closed_by']);
        });
    }
};
