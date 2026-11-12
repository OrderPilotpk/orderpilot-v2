<?php

namespace App\Domain\CommercialBilling\Contribution;

use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderInvoiceRecord;
use App\Models\User;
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
 * Records are append-only. A correction is a new record that supersedes exactly one earlier record, and only the latest
 * record of a chain is "current".
 */
final class AiProviderInvoiceService
{
    public function __construct(private readonly AiProviderCostLedger $ledger) {}

    /** @throws InvalidArgumentException */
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
                if ($supersedesId !== null) {
                    $previous = AiProviderInvoiceRecord::query()->whereKey($supersedesId)->lockForUpdate()->first();
                    if (! $previous || $previous->provider !== $provider) {
                        throw new InvalidArgumentException('AI_PROVIDER_INVOICE_SUPERSEDES_INVALID: The record to correct does not exist for this provider.');
                    }
                }

                return AiProviderInvoiceRecord::query()->create([
                    'provider' => $provider, 'period_start' => $start, 'period_end' => $end, 'invoiced_amount_usd' => $amountUsd,
                    'invoice_reference' => $reference, 'notes' => $notes, 'supersedes_id' => $supersedesId, 'recorded_by_id' => $actorId, 'created_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new InvalidArgumentException('AI_PROVIDER_INVOICE_DUPLICATE: This invoice reference is already recorded, or that record was already corrected.');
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
