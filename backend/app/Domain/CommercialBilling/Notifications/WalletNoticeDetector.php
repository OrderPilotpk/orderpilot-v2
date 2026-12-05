<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\CommercialNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Wallet notices (QA T34): funding-cycle spend thresholds (D1, 50 % and 90 %) and the insufficient-wallet episode (D10). READ ONLY:
 * it only SELECTs from the ledger and the wallet and never writes a financial row; the recorder writes the notification event.
 * A negative wallet balance (D8) is SuperAdmin-internal only and is NOT detected here (see BotAlertService).
 *
 * Funding cycle (D1): every verified top-up credit starts a cycle; the denominator is the TOTAL spendable balance (balance minus
 * holds) right after that credit, including any funds the restaurant already had, not the top-up amount alone. Spending = settled
 * debits (commission and add-ons) minus reversals of debits since that credit; OPEN HOLDS ARE NOT SPENDING. Thresholds use integer
 * arithmetic (spent * 100 >= denominator * percent). Each threshold fires once per cycle (dedupe key = the credit transaction id),
 * a refund never re-arms it, and a newer top-up closes the cycle: only the latest cycle is evaluated and a closed cycle's notice
 * is stale. A zero or negative denominator, or a reversed credit, gives no notice. One ledger row that crosses both thresholds is
 * recorded as two logical events, the 50 % one marked `combined_into` the 90 % one, which is the only one delivered (D12).
 *
 * Chronology: rows are ordered by LedgerChronology (second + the ledger's own balance chain), never by id. If the order of
 * same-second rows is not identified, or does not change the outcome, the restaurant fails closed (LedgerOrderUnresolved).
 *
 * The wording is PROVISIONAL (T34 copy is not approved) and the whole wallet-notice feature is behind its own switch.
 */
final class WalletNoticeDetector
{
    public const SPEND_50 = 'payg_wallet_spent_50';

    public const SPEND_90 = 'payg_wallet_spent_90';

    public const INSUFFICIENT = 'payg_wallet_insufficient';

    public const KINDS = [self::SPEND_50, self::SPEND_90, self::INSUFFICIENT];

    /**
     * The two spend thresholds: 50 % and the configured high one (default 75 %, owner decision of 5 Dec 2026). The high threshold's
     * stored kind keeps its original id `payg_wallet_spent_90`; the percentage shown to the owner always comes from the saved facts.
     *
     * @return array<int, string>
     */
    private static function thresholdKinds(): array
    {
        return [50 => self::SPEND_50, self::highPercent() => self::SPEND_90];
    }

    /** The high spend threshold in percent, kept strictly between the 50 % mark and 100 %. */
    private static function highPercent(): int
    {
        return max(51, min(99, (int) config('commercial_notifications.wallet.high_threshold_percent', 75)));
    }

    private const MAX_COMBINATIONS = 64;

    public function __construct(private readonly BusinessAccessPolicy $access, private readonly WalletService $wallet) {}

    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.wallet.enabled');
    }

    /**
     * @return list<array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable}>
     *
     * @throws LedgerOrderUnresolved
     */
    public function detect(Business $business, CarbonImmutable $now): array
    {
        if (! $this->eligible($business)) {
            return [];
        }
        $drafts = $this->spendDrafts($business);
        if (($insufficient = $this->insufficientDraft($business, $now)) !== null) {
            $drafts[] = $insufficient;
        }

        return $drafts;
    }

    private function eligible(Business $business): bool
    {
        return $this->access->isPrepaid($business) && ($business->approval_status ?? 'approved') === 'approved' && (bool) $business->is_active;
    }

    /**
     * The current funding cycle, or null (no valid cycle: no credit, credit reversed, denominator not positive).
     *
     * @return array{credit_id: string, credit_at: string, denominator: int, crossings: array<int, string>, combined: bool}|null
     *
     * @throws LedgerOrderUnresolved
     */
    private function cycle(string $businessId): ?array
    {
        $latest = DB::table('wallet_transactions')->where('business_id', $businessId)->where('type', 'credit')->where('source_type', WalletService::SOURCE_TOPUP)->max('created_at');
        if ($latest === null) {
            return null;
        }
        // Newest group first; every row from the latest top-up's second onward, each second with all its valid orders.
        $groups = array_reverse(LedgerChronology::groupsDescending($businessId, (string) $latest));
        // Bounded count: the running product never exceeds MAX_COMBINATIONS (so it can never overflow); it is checked after every group.
        $combinations = 1;
        foreach ($groups as $group) {
            $combinations *= count($group['orderings']);
            if ($combinations > self::MAX_COMBINATIONS) {
                throw new LedgerOrderUnresolved("The wallet ledger of restaurant {$businessId} has too many possible orders.");
            }
        }

        $outcomes = [];
        foreach ($this->combinations($groups) as $rows) {
            $outcomes[] = $this->evaluate($rows);
        }
        $signatures = array_unique(array_map(fn ($o) => json_encode($o), $outcomes));
        if (count($signatures) > 1) {
            throw new LedgerOrderUnresolved("The order of same-second wallet rows of restaurant {$businessId} changes the notification outcome.");
        }
        $outcome = $outcomes[0] ?? null;
        if ($outcome === null || DB::table('wallet_transactions')->where('reverses_transaction_id', $outcome['credit_id'])->exists()) {
            return null;
        }

        return $outcome['denominator'] > 0 ? $outcome : null;
    }

    /**
     * Every ascending flattening of the groups (the product of their valid orders).
     *
     * @param  list<array{at: string, orderings: list<list<object>>, end: array{0: int, 1: int}}>  $groups
     * @return \Generator<list<object>>
     */
    private function combinations(array $groups, int $i = 0, array $prefix = []): \Generator
    {
        if ($i === count($groups)) {
            yield $prefix;

            return;
        }
        foreach ($groups[$i]['orderings'] as $ordering) {
            yield from $this->combinations($groups, $i + 1, [...$prefix, ...$ordering]);
        }
    }

    /**
     * @param  list<object>  $rows  ascending
     * @return array{credit_id: string, credit_at: string, denominator: int, crossings: array<int, string>, combined: bool}|null
     */
    private function evaluate(array $rows): ?array
    {
        $creditIndex = null;
        foreach ($rows as $i => $row) {
            if ($row->type === 'credit' && $row->source_type === WalletService::SOURCE_TOPUP) {
                $creditIndex = $i;
            }
        }
        if ($creditIndex === null) {
            return null;
        }
        $credit = $rows[$creditIndex];
        $denominator = (int) $credit->balance_after_minor - (int) $credit->reserved_after_minor;   // total spendable right after the credit
        $crossings = [];
        $positions = [];
        $net = 0;
        foreach (array_slice($rows, $creditIndex + 1, null, true) as $i => $row) {
            if ($row->type === 'debit' || ($row->type === 'reversal' && $row->orig_type === 'debit')) {
                $net += -(int) $row->balance_delta_minor;
                foreach (array_keys(self::thresholdKinds()) as $percent) {
                    if ($denominator > 0 && ! isset($crossings[$percent]) && $net * 100 >= $denominator * $percent) {
                        $crossings[$percent] = (string) $row->created_at;
                        $positions[$percent] = $i;
                    }
                }
            }
        }

        return [
            'credit_id' => (string) $credit->id, 'credit_at' => (string) $credit->created_at, 'denominator' => $denominator, 'crossings' => $crossings,
            'combined' => isset($positions[50], $positions[self::highPercent()]) && $positions[50] === $positions[self::highPercent()],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function spendDrafts(Business $business): array
    {
        $cycle = $this->cycle((string) $business->id);
        if ($cycle === null) {
            return [];
        }
        $drafts = [];
        foreach ($cycle['crossings'] as $percent => $at) {
            $facts = [
                'cycle_credit_id' => $cycle['credit_id'], 'cycle_credit_at' => CarbonImmutable::parse($cycle['credit_at'], 'UTC')->toIso8601String(),
                'timezone' => $business->timezone ?: 'Asia/Karachi', 'threshold_percent' => $percent, 'denominator_minor' => $cycle['denominator'],
            ];
            if ($cycle['combined'] && $percent === 50) {
                $facts['combined_into'] = self::SPEND_90;      // recorded, never delivered on its own (D12)
            }
            if ($cycle['combined'] && $percent === self::highPercent()) {
                $facts['includes_thresholds'] = [50, self::highPercent()];
            }
            $drafts[] = [
                'business_id' => (string) $business->id, 'kind' => self::thresholdKinds()[$percent], 'dedupe_key' => $cycle['credit_id'],
                'facts' => $facts, 'occurred_at' => CarbonImmutable::parse($at, 'UTC'),
            ];
        }

        return $drafts;
    }

    /** D10: after the trial, available funds below the admission requirement (new paid WhatsApp AI orders only). */
    private function insufficientDraft(Business $business, CarbonImmutable $now): ?array
    {
        if ($business->trial_ends_at === null || $now->lessThan(CarbonImmutable::instance($business->trial_ends_at))) {
            return null;
        }
        $floor = $this->access->admissionFloorMinor($business);   // an unknown requirement (null) is never guessed
        if ($floor === null) {
            return null;
        }
        $available = (int) $this->wallet->summary((string) $business->id)['available_minor'];
        if ($available >= $floor) {
            return null;
        }
        $episode = $this->episodeKey($business, $floor);
        $exists = CommercialNotificationEvent::query()->where(['business_id' => $business->id, 'kind' => self::INSUFFICIENT, 'dedupe_key' => $episode])->exists();
        if (! $exists) {
            // PROVISIONAL, NOT APPROVED anti-flapping guard (see the PR description): a hold that dips the available funds again
            // and again must not notify on every order.
            $cooldown = (int) config('commercial_notifications.wallet.insufficient_cooldown_hours');
            if (CommercialNotificationEvent::query()->where(['business_id' => $business->id, 'kind' => self::INSUFFICIENT])->where('occurred_at', '>', $now->subHours($cooldown))->exists()) {
                return null;
            }
        }

        return [
            'business_id' => (string) $business->id, 'kind' => self::INSUFFICIENT, 'dedupe_key' => $episode, 'occurred_at' => $now,
            'facts' => ['timezone' => $business->timezone ?: 'Asia/Karachi', 'available_minor' => $available, 'admission_floor_minor' => $floor],
        ];
    }

    /**
     * A stable id of the CURRENT insufficient episode: the SECOND at which the available funds (judged by the state at the end of
     * each second, which is order-independent) first fell under the requirement in the current unbroken run; or the trial end when
     * the wallet was already insufficient at that moment.
     *
     * @throws LedgerOrderUnresolved
     */
    private function episodeKey(Business $business, int $floor): string
    {
        $trialEnd = CarbonImmutable::instance($business->trial_ends_at);
        $groups = LedgerChronology::groupsDescending((string) $business->id, null, fn (array $g) => $g['end'][0] - $g['end'][1] >= $floor);
        $run = array_values(array_filter($groups, fn (array $g) => $g['end'][0] - $g['end'][1] < $floor));
        $start = $run === [] ? null : end($run)['at'];

        return $start === null || CarbonImmutable::parse($start, 'UTC')->lessThanOrEqualTo($trialEnd)
            ? 'trial_end:'.$trialEnd->getTimestamp()
            : 'at:'.CarbonImmutable::parse($start, 'UTC')->getTimestamp();
    }

    /** Whether a recorded wallet event still describes the present (a stale notice is cancelled, never sent late). */
    public function stillRelevant(CommercialNotificationEvent $event, Business $business, CarbonImmutable $now): bool
    {
        if (! $this->eligible($business)) {
            return false;
        }
        try {
            if ($event->kind === self::INSUFFICIENT) {
                $floor = $this->access->admissionFloorMinor($business);

                return $floor !== null && $business->trial_ends_at !== null && $now->greaterThanOrEqualTo(CarbonImmutable::instance($business->trial_ends_at))
                    && (int) $this->wallet->summary((string) $business->id)['available_minor'] < $floor
                    && $this->episodeKey($business, $floor) === $event->dedupe_key;
            }
            $cycle = $this->cycle((string) $business->id);
        } catch (LedgerOrderUnresolved) {
            return false;   // fail closed: an unresolved ledger never sends
        }
        $hours = (int) config('commercial_notifications.wallet.spend_relevant_hours');

        return $cycle !== null && $cycle['credit_id'] === $event->dedupe_key && $event->occurred_at->greaterThan($now->subHours($hours));
    }
}
