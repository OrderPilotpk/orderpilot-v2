<?php

namespace App\Domain\CommercialBilling\Contribution;

use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderInvoiceRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Provider invoices versus OrderPilot's estimated AI cost (Phase 4, plan §5.5: "keep estimated vs reconciled cost").
 *
 * A SuperAdmin records what a provider actually invoiced for a period (USD). The comparison puts that next to the ESTIMATED
 * USD cost of OrderPilot-paid (managed) calls of the same provider and period, and shows the difference. The estimate is not
 * adjusted to the invoice and invoices are not allocated to restaurants: per-restaurant AI cost stays "estimated", which is
 * what it is. Unpriced or unmetered calls are reported as a count, because their cost is unknown, so a comparison never
 * presents an incomplete estimate as complete.
 *
 * Model (Phase 4 review): ONE active reconciliation per provider and period. A provider/period slot has revisions 1, 2, …;
 * the latest is current. Records are append-only; a correction is the next revision of the same slot. Periods of one
 * provider never overlap, so no estimated cost is compared against two invoices.
 */
final class AiProviderInvoiceService
{
    public function __construct(private readonly AiProviderCostLedger $ledger) {}

    /**
     * Records a provider invoice for a provider and period (USD), as ONE active reconciliation per provider/period:
     *  - no `$supersedesId`: the first record (revision 1) of that slot. Refused if the slot already has a record
     *    (409 `AI_PROVIDER_INVOICE_PERIOD_EXISTS`: correct the current record instead) or if the period overlaps another
     *    period of the same provider (409 `AI_PROVIDER_INVOICE_PERIOD_OVERLAP`), so no estimate is ever compared twice.
     *  - `$supersedesId`: a correction, i.e. the next revision of the SAME slot. The record it names must be the current
     *    (latest) revision of exactly this provider and period. Another provider or period is refused
     *    (422 `AI_PROVIDER_INVOICE_CROSS_PERIOD_CORRECTION`; no period-reclassification contract exists), and an earlier
     *    revision is refused (409 `AI_PROVIDER_INVOICE_STALE_CORRECTION`).
     * Concurrent writers for one provider are serialized (transaction-scoped advisory lock on PostgreSQL). The unique
     * (provider, period_start, period_end, revision), (provider, invoice_reference) and supersedes_id indexes are the backstop.
     *
     * @throws InvalidArgumentException
     */
    public function record(string $provider, CarbonInterface $start, CarbonInterface $end, string $amountUsd, string $reference, ?string $notes, string $actorId, ?string $supersedesId = null): AiProviderInvoiceRecord
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new InvalidArgumentException('AI_PROVIDER_INVOICE_FORBIDDEN: Only a SuperAdmin can record a provider invoice.');
        }
        $provider = strtolower(trim($provider));
        if (! preg_match('/^[a-z0-9_-]{2,40}$/', $provider)) {
            throw new InvalidArgumentException('AI_PROVIDER_INVOICE_PROVIDER_INVALID: Name the provider (for example gemini or bedrock).');
        }
        $start = CarbonImmutable::instance($start)->utc()->startOfSecond();
        $end = CarbonImmutable::instance($end)->utc()->startOfSecond();
        if (! $end->greaterThan($start)) {
            throw new InvalidArgumentException('AI_PROVIDER_INVOICE_PERIOD_INVALID: The period must end after it starts.');
        }
        if (! preg_match('/^\d{1,12}(\.\d{1,12})?$/', $amountUsd)) {
            throw new InvalidArgumentException('AI_PROVIDER_INVOICE_AMOUNT_INVALID: The invoiced amount must be a non-negative USD amount.');
        }
        $reference = trim($reference);
        if (mb_strlen($reference) < 3 || mb_strlen($reference) > 120) {
            throw new InvalidArgumentException('AI_PROVIDER_INVOICE_REFERENCE_REQUIRED: An invoice reference of 3 to 120 characters is required.');
        }

        try {
            return DB::transaction(function () use ($provider, $start, $end, $amountUsd, $reference, $notes, $actorId, $supersedesId): AiProviderInvoiceRecord {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(?)', [crc32('ai_provider_invoice:'.$provider)]);
                }
                $sameSlot = fn () => AiProviderInvoiceRecord::query()->where('provider', $provider)->where('period_start', $start)->where('period_end', $end);

                if ($supersedesId === null) {
                    if ($sameSlot()->exists()) {
                        throw new InvalidArgumentException('AI_PROVIDER_INVOICE_PERIOD_EXISTS: This provider and period already have a reconciliation. Record a correction of its current record instead.');
                    }
                    $overlap = AiProviderInvoiceRecord::query()->where('provider', $provider)->where('period_start', '<', $end)->where('period_end', '>', $start)->exists();
                    if ($overlap) {
                        throw new InvalidArgumentException('AI_PROVIDER_INVOICE_PERIOD_OVERLAP: This period overlaps another invoice period of the same provider; the same costs would be compared twice.');
                    }
                    $revision = 1;
                } else {
                    $previous = AiProviderInvoiceRecord::query()->whereKey($supersedesId)->lockForUpdate()->first();
                    if (! $previous || $previous->provider !== $provider || ! $previous->period_start->equalTo($start) || ! $previous->period_end->equalTo($end)) {
                        throw new InvalidArgumentException('AI_PROVIDER_INVOICE_CROSS_PERIOD_CORRECTION: A correction must be for the same provider and exactly the same period as the record it corrects.');
                    }
                    if ((int) $sameSlot()->max('revision') !== (int) $previous->revision) {
                        throw new InvalidArgumentException('AI_PROVIDER_INVOICE_STALE_CORRECTION: That record was already corrected. Correct its current record instead.');
                    }
                    $revision = (int) $previous->revision + 1;
                }

                return AiProviderInvoiceRecord::query()->create([
                    'provider' => $provider, 'period_start' => $start, 'period_end' => $end, 'invoiced_amount_usd' => $amountUsd,
                    'invoice_reference' => $reference, 'notes' => $notes, 'revision' => $revision, 'supersedes_id' => $supersedesId,
                    'recorded_by_id' => $actorId, 'created_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new InvalidArgumentException(match (true) {
                    str_contains($message, 'reference') => 'AI_PROVIDER_INVOICE_DUPLICATE: This invoice reference is already recorded.',
                    $supersedesId === null => 'AI_PROVIDER_INVOICE_PERIOD_EXISTS: This provider and period already have a reconciliation.',
                    default => 'AI_PROVIDER_INVOICE_STALE_CORRECTION: That record was already corrected.',
                });
            }

            throw $exception;
        }
    }

    /**
     * Current (not superseded) invoice records overlapping the period, each with its estimate comparison.
     *
     * @return list<array<string, mixed>>
     */
    public function comparisons(?CarbonInterface $start = null, ?CarbonInterface $end = null): array
    {
        $superseded = AiProviderInvoiceRecord::query()->whereNotNull('supersedes_id')->pluck('supersedes_id')->all();

        return AiProviderInvoiceRecord::query()
            ->whereNotIn('id', $superseded)
            ->when($start !== null && $end !== null, fn ($q) => $q->where('period_start', '<', $end)->where('period_end', '>', $start))
            ->orderBy('provider')->orderBy('period_start')->get()
            ->map(fn (AiProviderInvoiceRecord $record) => $this->compare($record))->values()->all();
    }

    /** @return array<string, mixed> */
    public function compare(AiProviderInvoiceRecord $record): array
    {
        $rows = collect($this->ledger->summarize($record->period_start, $record->period_end, null, $record->provider));
        $usd = fn (Collection $c, string $bucket) => $c->reduce(fn (string $sum, array $r) => DecimalMath::add($sum, $r[$bucket]['cost_usd']), '0');
        $resolvedUsd = $usd($rows, 'resolved');
        $unconvertedUsd = $usd($rows, 'unconverted');
        $estimatedUsd = DecimalMath::add($resolvedUsd, $unconvertedUsd);
        $unknown = $rows->sum(fn (array $r) => $r['unpriced']['calls'] + $r['metering_incomplete']['calls']);

        return [
            'id' => (string) $record->id,
            'provider' => $record->provider,
            'period' => ['start' => $record->period_start->toIso8601String(), 'end' => $record->period_end->toIso8601String(), 'semantics' => '[start,end)'],
            'invoice_reference' => $record->invoice_reference,
            'revision' => (int) $record->revision,
            'supersedes_id' => $record->supersedes_id,
            'invoiced_usd' => DecimalMath::normalize((string) $record->invoiced_amount_usd),
            'estimated_usd' => DecimalMath::normalize($estimatedUsd),
            'difference_usd' => DecimalMath::subtract((string) $record->invoiced_amount_usd, $estimatedUsd), // invoiced − estimated
            'estimated_calls' => $rows->sum(fn (array $r) => $r['resolved']['calls'] + $r['unconverted']['calls']),
            'calls_with_unknown_cost' => $unknown,
            'estimate_complete' => $unknown === 0,
            'scope' => 'OrderPilot-paid (managed) calls of this provider; restaurant-paid (BYOK) calls excluded. Not allocated to restaurants.',
            'recorded_by_id' => $record->recorded_by_id,
            'recorded_at' => $record->created_at?->toIso8601String(),
        ];
    }
}
