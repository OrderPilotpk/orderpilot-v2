<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = 'ai.managed_service_fee_percent';

    public function up(): void
    {
        DB::table('system_settings')->insertOrIgnore([
            'key' => self::KEY,
            'value' => json_encode(['percent' => '10.000']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', self::KEY)->delete();
    }
};
