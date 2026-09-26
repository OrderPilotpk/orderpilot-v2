<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Additive idempotent repair: clear delivery_address where it was improperly copied from notes
        DB::table('customers')
            ->whereNotNull('delivery_address')
            ->whereNotNull('notes')
            ->whereColumn('delivery_address', 'notes')
            ->where('notes', '!=', '')
            ->update([
                'delivery_address' => null,
            ]);
    }

    public function down(): void
    {
        // Non-destructive: do not re-corrupt delivery_address on rollback
    }
};
