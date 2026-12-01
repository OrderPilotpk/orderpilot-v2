<?php

namespace App\Domain\WhatsApp\Billing;

use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMetaUsagePoint;
use App\Models\WhatsAppMetaUsageSync;
use App\Services\SensitiveDataRedactor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads Meta's own per-day message counts for one business number from the WhatsApp Business Account's `pricing_analytics`
 * (Graph API, DAILY granularity, broken down by pricing category and type, filtered to the number), and stores them.
 *
 * Meta's days follow the Messaging account's own timezone, Meta's figures are approximate and arrive with a delay of a few hours, and
 * cost is not reported for an account on a partner's credit line (stored as null, never 0). The window read replaces what was stored
 * for it, so later corrections from Meta win. Nothing is charged to anyone; it never throws: a failure is recorded on the sync row.
 */
final class MetaPricingAnalyticsSync
{
    private const MAX_PAGES = 20;

    public function __construct(private readonly MetaCloudGateway $gateway) {}

    /** @return array{ok: bool, points: int, error: ?string} */
    public function syncConnection(WhatsAppConnection $connection, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $waba = (string) $connection->meta_waba_id;
        $phoneId = (string) $connection->meta_phone_number_id;
        $sync = WhatsAppMetaUsageSync::query()->firstOrNew(['phone_number_id' => $phoneId]);
        $sync->fill(['business_id' => $connection->business_id, 'waba_id' => $waba, 'last_attempt_at' => now()]);

        try {
            $token = $this->gateway->tokenFor($connection);
            if ($waba === '' || $phoneId === '' || $token === null) {
                return $this->fail($sync, 'The connection has no WhatsApp Business Account, number or token.');
            }
            $version = (string) env('META_GRAPH_API_VERSION', 'v21.0');
            $digits = $this->displayDigits($connection, $token, $version);
            if ($digits === '') {
                return $this->fail($sync, 'Meta did not return the display number of this phone number.');
            }
            $currency = $sync->currency ?: $this->currency($waba, $token, $version);

            $field = sprintf(
                'pricing_analytics.start(%d).end(%d).granularity(DAILY).phone_numbers(%s).dimensions(%s)',
                $from->getTimestamp(), $to->getTimestamp(), json_encode([$digits]), json_encode(['PRICING_CATEGORY', 'PRICING_TYPE']),
            );
            $res = Http::connectTimeout(10)->timeout(30)->withToken($token)
                ->get("https://graph.facebook.com/{$version}/{$waba}", ['fields' => $field]);
            if (! $res->successful()) {
                return $this->fail($sync, 'Meta refused the analytics request ('.$res->status().'): '.(string) ($res->json('error.message') ?? 'no message'));
            }

            $rows = [];
            $page = (array) ($res->json('pricing_analytics') ?? []);
            for ($i = 0; $i < self::MAX_PAGES; $i++) {
                foreach ((array) ($page['data'] ?? []) as $series) {
                    foreach ((array) ($series['data_points'] ?? []) as $p) {
                        $row = $this->row($p, $connection, $waba, $phoneId, $currency);
                        if ($row !== null) {
                            $key = $row['bucket_start'].'|'.$row['pricing_category'].'|'.$row['pricing_type'];
                            $rows[$key] = isset($rows[$key]) ? $this->addTo($rows[$key], $row) : $row;
                        }
                    }
                }
                $next = $page['paging']['next'] ?? null;
                if (! is_string($next) || $next === '') {
                    break;
                }
                $more = Http::connectTimeout(10)->timeout(30)->withToken($token)->get($next);
                if (! $more->successful()) {
                    return $this->fail($sync, 'Meta refused a further analytics page ('.$more->status().').');
                }
                $page = (array) ($more->json('pricing_analytics') ?? $more->json() ?? []);
            }

            // Meta's days start at the account's midnight, so a returned day can start a little before $from: the replaced window
            // reaches back to the earliest day returned, so nothing read now can collide with a row stored by an earlier read.
            $replaceFrom = $from;
            foreach ($rows as $row) {
                $start = CarbonImmutable::parse($row['bucket_start'], 'UTC');
                if ($start->lessThan($replaceFrom)) {
                    $replaceFrom = $start;
                }
            }
            DB::transaction(function () use ($phoneId, $replaceFrom, $from, $to, $rows, $sync, $currency): void {
                WhatsAppMetaUsagePoint::query()->where('phone_number_id', $phoneId)
                    ->where('bucket_start', '>=', $replaceFrom)->where('bucket_start', '<', $to)->delete();
                foreach ($rows as $row) {
                    WhatsAppMetaUsagePoint::query()->create($row);
                }
                $coveredFrom = $sync->covered_from && CarbonImmutable::instance($sync->covered_from)->lessThan($from) ? $sync->covered_from : $from;
                $sync->fill(['covered_from' => $coveredFrom, 'covered_until' => $to, 'synced_at' => now(), 'last_error' => null, 'currency' => $currency])->save();
            });

            return ['ok' => true, 'points' => count($rows), 'error' => null];
        } catch (Throwable $e) {
            return $this->fail($sync, 'Meta analytics could not be read: '.$e->getMessage());
        }
    }

    /** @param array<string, mixed> $p @return array<string, mixed>|null */
    private function row(array $p, WhatsAppConnection $connection, string $waba, string $phoneId, ?string $currency): ?array
    {
        if (! isset($p['start'], $p['end']) || ! is_numeric($p['start']) || ! is_numeric($p['end'])) {
            return null;
        }
        $volume = isset($p['volume']) && is_numeric($p['volume']) ? max(0, (int) $p['volume']) : 0;
        $cost = isset($p['cost']) && is_numeric($p['cost']) ? number_format((float) $p['cost'], 6, '.', '') : null;

        return [
            'business_id' => $connection->business_id,
            'phone_number_id' => $phoneId,
            'waba_id' => $waba,
            'bucket_start' => CarbonImmutable::createFromTimestampUTC((int) $p['start'])->toDateTimeString(),
            'bucket_end' => CarbonImmutable::createFromTimestampUTC((int) $p['end'])->toDateTimeString(),
            'pricing_category' => strtolower((string) ($p['pricing_category'] ?? 'unknown')) ?: 'unknown',
            'pricing_type' => strtolower((string) ($p['pricing_type'] ?? 'unknown')) ?: 'unknown',
            'volume' => $volume,
            'cost' => $cost,
            'currency' => $cost === null ? null : $currency,
            'fetched_at' => now()->toDateTimeString(),
        ];
    }

    /** Two data points for the same day, category and type (e.g. split by another dimension): their volumes and costs add up. */
    private function addTo(array $a, array $b): array
    {
        $a['volume'] += $b['volume'];
        $a['cost'] = $a['cost'] === null && $b['cost'] === null ? null : number_format((float) $a['cost'] + (float) $b['cost'], 6, '.', '');

        return $a;
    }

    /** The number as Meta's analytics name it: digits only, from the connection or, if missing, from Meta. */
    private function displayDigits(WhatsAppConnection $connection, string $token, string $version): string
    {
        $digits = preg_replace('/\D+/', '', (string) $connection->display_phone_number) ?? '';
        if (strlen($digits) >= 8) {
            return $digits;
        }
        $res = Http::connectTimeout(10)->timeout(20)->withToken($token)
            ->get("https://graph.facebook.com/{$version}/{$connection->meta_phone_number_id}", ['fields' => 'display_phone_number']);

        return preg_replace('/\D+/', '', (string) $res->json('display_phone_number')) ?? '';
    }

    /** The Messaging account's currency (Meta reports cost in it); null if Meta does not say. */
    private function currency(string $waba, string $token, string $version): ?string
    {
        try {
            $res = Http::connectTimeout(10)->timeout(20)->withToken($token)->get("https://graph.facebook.com/{$version}/{$waba}", ['fields' => 'currency']);
            $currency = strtoupper(trim((string) $res->json('currency')));

            return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{ok: false, points: 0, error: string} */
    private function fail(WhatsAppMetaUsageSync $sync, string $error): array
    {
        $error = mb_substr(SensitiveDataRedactor::forLog($error), 0, 480);
        try {
            $sync->fill(['last_error' => $error])->save();
        } catch (Throwable) {
            // the sync row is bookkeeping only; a failure to save it must not hide the original error
        }

        return ['ok' => false, 'points' => 0, 'error' => $error];
    }
}
