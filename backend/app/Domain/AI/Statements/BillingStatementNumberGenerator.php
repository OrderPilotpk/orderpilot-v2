<?php

namespace App\Domain\AI\Statements;

use Illuminate\Support\Facades\DB;

class BillingStatementNumberGenerator
{
    public function next(string $periodKey): string
    {
        DB::table('business_ai_statement_sequences')->insertOrIgnore([
            'period_key' => $periodKey, 'next_number' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sequence = DB::table('business_ai_statement_sequences')->where('period_key', $periodKey)->lockForUpdate()->first();
        $number = (int) $sequence->next_number;
        DB::table('business_ai_statement_sequences')->where('period_key', $periodKey)->update(['next_number' => $number + 1, 'updated_at' => now()]);

        return 'AI-'.$periodKey.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
