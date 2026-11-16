<?php

namespace App\Domain\CommercialBilling\Notifications;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\CommercialNotificationEvent;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Wallet notices (QA T34): funding-cycle spend thresholds (D1, 50 % and 90 %) and the insufficient-wallet episode (D10). READ ONLY:
 * it only SELECTs from the ledger and the wallet and never writes a financial row; the recorder writes the notification event.
 * A negative wallet balance (D8) is SuperAdmin-internal only and is NOT detected here (see BotAlertService).
 *
 * Funding cycle (D1): every verified top-up credit starts a cycle; the denominator is the spendable balance right after that
 * credit (balance minus holds). Spending = settled debits (commission and add-ons) minus reversals of debits since that credit;
 * OPEN HOLDS ARE NOT SPENDING. Thresholds use integer arithmetic (spent * 100 >= denominator * percent). Each threshold fires once
 * per cycle (dedupe key = the credit transaction id), a refund never re-arms it, and a newer top-up closes the cycle: only the
 * latest cycle is evaluated and a closed cycle's notice is stale. A zero or negative denominator, or a reversed credit, gives no
 * notice. One ledger row that crosses both thresholds is recorded as two logical events, the 50 % one marked `combined_into` the
 * 90 % one, which is the only one delivered (D12).
 *
 * The wording is PROVISIONAL (T34 copy is not approved) and the whole wallet-notice feature is behind its own switch.
 */
final class WalletNoticeDetector
{
    public const SPEND_50 = 'payg_wallet_spent_50';

    public const SPEND_90 = 'payg_wallet_spent_90';

    public const INSUFFICIENT = 'payg_wallet_insufficient';

    public const KINDS = [self::SPEND_50, self::SPEND_90, self::INSUFFICIENT];

    private const THRESHOLD_KIND = [50 => self::SPEND_50, 90 => self::SPEND_90];

    public function __construct(private readonly BusinessAccessPolicy $access, private readonly WalletService $wallet) {}

    public static function enabled(): bool
    {
        return (bool) config('commercial_notifications.wallet.enabled');
    }

    /**
     * @return list<array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable}>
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

    /** The latest verified top-up credit, or null (also null when that credit was itself reversed: no valid cycle). */
    private function currentCredit(string $businessId): ?WalletTransaction
    {
        $credit = WalletTransaction::withoutGlobalScopes()->where('business_id', $businessId)->where('type', WalletTransaction::TYPE_CREDIT)
            ->where('source_type', WalletService::SOURCE_TOPUP)->orderByDesc('created_at')->orderByDesc('id')->first();

        return $credit !== null && ! WalletTransaction::withoutGlobalScopes()->where('reverses_transaction_id', $credit->id)->exists() ? $credit : null;
    }

    /** @return list<array<string, mixed>> */
    private function spendDrafts(Business $business): array
    {
        $credit = $this->currentCredit((string) $business->id);
        if ($credit === null) {
            return [];
        }
        $denominator = (int) $credit->balance_after_minor - (int) $credit->reserved_after_minor;   // spendable right after the credit
        if ($denominator <= 0) {
            return [];
        }

        // The first ledger row at which the running net spend reaches each threshold. A refund can lower the running total, but a
        // threshold that was reached stays reached: the event is keyed to the cycle and never re-armed.
        $crossedAt = [];
        $net = 0;
        foreach ($this->spendRows((string) $business->id, $credit) as $row) {
            $net += $row['spend_delta'];
            foreach (array_keys(self::THRESHOLD_KIND) as $percent) {
                if (! isset($crossedAt[$percent]) && $net * 100 >= $denominator * $percent) {
                    $crossedAt[$percent] = ['id' => $row['id'], 'at' => CarbonImmutable::parse($row['created_at'], 'UTC'), 'net' => $net];
                }
            }
        }

        $combined = isset($crossedAt[50], $crossedAt[90]) && $crossedAt[50]['id'] === $crossedAt[90]['id'];
        $drafts = [];
        foreach ($crossedAt as $percent => $crossing) {
            $facts = [
                'cycle_credit_id' => (string) $credit->id, 'cycle_credit_at' => CarbonImmutable::parse($credit->created_at)->utc()->toIso8601String(),
                'timezone' => $business->timezone ?: 'Asia/Karachi', 'threshold_percent' => $percent, 'denominator_minor' => $denominator,
                'spent_minor_at_crossing' => $crossing['net'], 'crossing_transaction_id' => $crossing['id'],
            ];
            if ($combined && $percent === 50) {
                $facts['combined_into'] = self::SPEND_90;      // recorded, never delivered on its own (D12)
            }
            if ($combined && $percent === 90) {
                $facts['includes_thresholds'] = [50, 90];
            }
            $drafts[] = [
                'business_id' => (string) $business->id, 'kind' => self::THRESHOLD_KIND[$percent], 'dedupe_key' => (string) $credit->id,
                'facts' => $facts, 'occurred_at' => $crossing['at'],
            ];
        }

        return $drafts;
    }

    /** @return list<array{id: string, created_at: string, spend_delta: int}> ledger rows after the credit that change spending, in order */
    private function spendRows(string $businessId, WalletTransaction $credit): array
    {
        return DB::table('wallet_transactions as t')
            ->leftJoin('wallet_transactions as o', 'o.id', '=', 't.reverses_transaction_id')
            ->where('t.business_id', $businessId)->where('t.id', '!=', $credit->id)->where('t.created_at', '>=', $credit->created_at)
            ->where(fn ($q) => $q->where('t.type', WalletTransaction::TYPE_DEBIT)->orWhere(fn ($q) => $q->where('t.type', WalletTransaction::TYPE_REVERSAL)->where('o.type', WalletTransaction::TYPE_DEBIT)))
            // Same-second rows: debits before reversals, then id, so the order (and therefore every crossing) is deterministic.
            ->orderBy('t.created_at')->orderByRaw("case when t.type = 'debit' then 0 else 1 end")->orderBy('t.id')
            ->get(['t.id', 't.created_at', 't.balance_delta_minor'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'created_at' => (string) $r->created_at, 'spend_delta' => -(int) $r->balance_delta_minor])
            ->all();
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
            // Provisional anti-flapping guard: a hold that dips the available funds again and again must not notify on every order.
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
     * A stable id of the CURRENT insufficient episode: the ledger row that first took the available funds under the requirement in
     * the current unbroken run (so repeated scheduler runs, and a top-up followed by a later dip, are told apart); or the trial end
     * when the wallet was already insufficient at that moment.
     */
    private function episodeKey(Business $business, int $floor): string
    {
        $trialEnd = CarbonImmutable::instance($business->trial_ends_at);
        $start = null;
        $rows = DB::table('wallet_transactions')->where('business_id', $business->id)->orderByDesc('created_at')->orderByDesc('id')
            ->get(['id', 'created_at', 'balance_after_minor', 'reserved_after_minor']);
        foreach ($rows as $row) {
            if ((int) $row->balance_after_minor - (int) $row->reserved_after_minor >= $floor) {
                break;
            }
            $start = $row;
        }

        return $start === null || CarbonImmutable::parse($start->created_at, 'UTC')->lessThanOrEqualTo($trialEnd)
            ? 'trial_end:'.$trialEnd->getTimestamp()
            : 'tx:'.$start->id;
    }

    /** Whether a recorded wallet event still describes the present (a stale notice is cancelled, never sent late). */
    public function stillRelevant(CommercialNotificationEvent $event, Business $business, CarbonImmutable $now): bool
    {
        if (! $this->eligible($business)) {
            return false;
        }
        if ($event->kind === self::INSUFFICIENT) {
            $floor = $this->access->admissionFloorMinor($business);

            return $floor !== null && $business->trial_ends_at !== null && $now->greaterThanOrEqualTo(CarbonImmutable::instance($business->trial_ends_at))
                && (int) $this->wallet->summary((string) $business->id)['available_minor'] < $floor
                && $this->episodeKey($business, $floor) === $event->dedupe_key;
        }
        $credit = $this->currentCredit((string) $business->id);
        $hours = (int) config('commercial_notifications.wallet.spend_relevant_hours');

        return $credit !== null && (string) $credit->id === $event->dedupe_key && $event->occurred_at->greaterThan($now->subHours($hours));
    }
}
