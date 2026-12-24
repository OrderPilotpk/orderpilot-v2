<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Human-readable, unique invoice numbers: OPS-YYYYMM-NNNNNN, sequential per month from the locked `subscription_invoice_counters` row.
 * The month is the platform's local month (Asia/Karachi) of the issue time, not the restaurant's, because one counter serves every
 * restaurant. The increment runs in the caller's transaction, so a rolled-back issuance gives its number back (gap-tolerant but never
 * duplicated); the UPDATE takes the row lock, so concurrent issuers queue on it and each reads its own value. The unique index on
 * `invoice_number` is the last line of defence.
 */
final class InvoiceNumberGenerator
{
    public const PREFIX = 'OPS';

    public const TIMEZONE = 'Asia/Karachi';

    public function next(CarbonImmutable $issuedAt): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Invoice numbers must be allocated inside the issuing transaction.');
        }
        $key = $issuedAt->setTimezone(self::TIMEZONE)->format('Ym');
        DB::table('subscription_invoice_counters')->insertOrIgnore(['period_key' => $key, 'last_number' => 0]);
        DB::table('subscription_invoice_counters')->where('period_key', $key)->update(['last_number' => DB::raw('last_number + 1')]);
        $number = (int) DB::table('subscription_invoice_counters')->where('period_key', $key)->value('last_number');

        return sprintf('%s-%s-%06d', self::PREFIX, $key, $number);
    }
}
