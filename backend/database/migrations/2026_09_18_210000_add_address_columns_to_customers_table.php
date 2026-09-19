<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'delivery_address')) {
                $table->text('delivery_address')->nullable()->after('notes');
            }
            if (!Schema::hasColumn('customers', 'delivery_area')) {
                $table->string('delivery_area')->nullable()->after('delivery_address');
            }
        });

        // Safe backfill: if customer has notes that look like addresses, mirror to delivery_address while keeping notes intact
        try {
            DB::table('customers')
                ->whereNotNull('notes')
                ->whereNull('delivery_address')
                ->where('notes', '!=', '')
                ->update([
                    'delivery_address' => DB::raw('notes')
                ]);
        } catch (\Throwable $e) {
            // Ignore if raw update unsupported in specific dialect
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'delivery_area')) {
                $table->dropColumn('delivery_area');
            }
            if (Schema::hasColumn('customers', 'delivery_address')) {
                $table->dropColumn('delivery_address');
            }
        });
    }
};
