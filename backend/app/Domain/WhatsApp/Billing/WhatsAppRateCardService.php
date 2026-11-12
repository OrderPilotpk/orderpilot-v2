<?php

namespace App\Domain\WhatsApp\Billing;

use App\Models\User;
use App\Models\WhatsAppRateVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Meta's published price per DELIVERED message, by recipient market (calling code) and pricing category, effective-dated,
 * append-only, with the source recorded (plan §6.1: never hard-coded). Used only to ESTIMATE Meta cost from captured
 * billing evidence.
 */
final class WhatsAppRateCardService
{
    public const CATEGORIES = ['marketing', 'utility', 'authentication', 'authentication_international', 'service'];

    /** @throws InvalidArgumentException */
    public function record(string $market, string $category, string $currency, string $rate, CarbonInterface $effectiveFrom, string $sourceReference, ?string $notes, string $actorId): WhatsAppRateVersion
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new InvalidArgumentException('WHATSAPP_RATE_FORBIDDEN: Only a SuperAdmin can record Meta rates.');
        }
        if (! preg_match('/^\d{1,4}$/', $market)) {
            throw new InvalidArgumentException('WHATSAPP_RATE_MARKET_INVALID: The market is the recipient\'s international calling code, e.g. 92.');
        }
        $category = strtolower(trim($category));
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('WHATSAPP_RATE_CATEGORY_INVALID: Category must be one of '.implode(', ', self::CATEGORIES).'.');
        }
        $currency = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('WHATSAPP_RATE_CURRENCY_INVALID: A three-letter currency is required.');
        }
        if (! preg_match('/^\d{1,8}(\.\d{1,12})?$/', $rate)) {
            throw new InvalidArgumentException('WHATSAPP_RATE_AMOUNT_INVALID: The rate must be a non-negative amount per delivered message.');
        }
        $sourceReference = trim($sourceReference);
        if (mb_strlen($sourceReference) < 3 || mb_strlen($sourceReference) > 255) {
            throw new InvalidArgumentException('WHATSAPP_RATE_SOURCE_REQUIRED: Record where the rate comes from (Meta rate card URL or document).');
        }

        try {
            // Its own transaction (a savepoint when nested): on PostgreSQL a unique violation aborts the enclosing transaction.
            return DB::transaction(fn (): WhatsAppRateVersion => WhatsAppRateVersion::query()->create([
                'market' => $market, 'category' => $category, 'currency' => $currency, 'rate' => $rate,
                'effective_from' => CarbonImmutable::instance($effectiveFrom)->utc()->startOfSecond(), 'source_reference' => $sourceReference,
                'notes' => $notes, 'recorded_by_id' => $actorId, 'created_at' => now(),
            ]));
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new InvalidArgumentException('WHATSAPP_RATE_DUPLICATE: A rate for this market and category already takes effect at that time.');
            }

            throw $exception;
        }
    }

    /** @return Collection<int, WhatsAppRateVersion> */
    public function all(): Collection
    {
        return WhatsAppRateVersion::query()->orderBy('market')->orderBy('category')->orderBy('effective_from')->get();
    }

    /**
     * A resolver over the whole rate card (one query): the rate in force for a market and category at a time, or null.
     *
     * @return callable(?string, string, CarbonInterface): ?WhatsAppRateVersion
     */
    public function resolver(): callable
    {
        $rates = WhatsAppRateVersion::query()->orderBy('effective_from')->get()->groupBy(fn (WhatsAppRateVersion $r) => $r->market.'|'.$r->category);

        return function (?string $market, string $category, CarbonInterface $at) use ($rates): ?WhatsAppRateVersion {
            $found = null;
            foreach ($market === null ? [] : ($rates[$market.'|'.$category] ?? []) as $rate) {
                if ($rate->effective_from->lessThanOrEqualTo($at)) {
                    $found = $rate;
                }
            }

            return $found;
        };
    }
}
