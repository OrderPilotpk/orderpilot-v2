<?php

namespace App\Domain\CommercialBilling\Admin;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Payg\CommissionTermsPresenter;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\CommercialFinanceIncident;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9: SuperAdmin read model of the PAYG (prepaid) cohort — cohorts, wallet health, commercial access, finance incidents,
 * anomalies and one restaurant's financial detail. READ ONLY, and it never computes a balance of its own:
 *
 *  - every money figure is a column of `business_wallets` (what WalletService::summary reads), a sum over the append-only
 *    `wallet_transactions` / `wallet_reservations` ledger, or a row of `wallet_topups`;
 *  - the "ledger mismatch" anomaly applies, in one SQL aggregate, the same three invariants as WalletService::verifyIntegrity()
 *    (balance = Σ balance deltas, reserved = Σ reserved deltas, reserved = Σ active holds); a restaurant's detail uses
 *    verifyIntegrity() itself, and a test keeps the two in step;
 *  - access states are read through CommercialAccessLifecycle (off by default), commission terms through
 *    CommissionTermsPresenter (the same terms the restaurant sees).
 *
 * Soft-deleted restaurants are not part of the cohort. Nothing is cached, so a figure is as current as the ledger.
 */
final class PrepaidAdminReadService
{
    public const COHORTS = ['all', 'trial', 'post_trial', 'no_available', 'negative', 'grace', 'paused', 'suspended', 'incident', 'mismatch', 'no_stored_pricing', 'pricing_unavailable'];

    public const SORTS = ['name', 'balance', 'available', 'trial_ends_at'];

    public const MAX_PER_PAGE = 50;

    private const BALANCE = 'COALESCE(w.balance_minor, 0)';

    private const RESERVED = 'COALESCE(w.reserved_minor, 0)';

    public function __construct(
        private readonly CommercialAccessLifecycle $lifecycle,
        private readonly CommissionTermsPresenter $terms,
        private readonly WalletService $wallet,
        private readonly PaygPricingSettingsService $paygSettings,
        private readonly PaygPricingResolver $pricingResolver,
    ) {}

    /** @return array<string, mixed> */
    public function overview(): array
    {
        return $this->snapshot(fn () => $this->buildOverview());
    }

    /** @return array<string, mixed> */
    private function buildOverview(): array
    {
        $now = CarbonImmutable::now();
        $stamp = $now->toDateTimeString();
        $available = '('.self::BALANCE.' - '.self::RESERVED.')';
        $approved = "(b.approval_status IS NULL OR b.approval_status = 'approved')";

        $row = $this->cohort()->selectRaw(
            'COUNT(*) as total,'
            .' SUM(CASE WHEN b.trial_ends_at IS NOT NULL AND b.trial_ends_at > ? THEN 1 ELSE 0 END) as trial_active,'
            .' SUM(CASE WHEN b.trial_ends_at IS NOT NULL AND b.trial_ends_at <= ? THEN 1 ELSE 0 END) as trial_ended,'
            .' SUM(CASE WHEN b.trial_ends_at IS NULL THEN 1 ELSE 0 END) as no_trial_dates,'
            ." SUM(CASE WHEN b.trial_ends_at IS NOT NULL AND b.trial_ends_at <= ? AND {$available} <= 0 THEN 1 ELSE 0 END) as no_available_after_trial,"
            .' SUM(CASE WHEN '.self::BALANCE.' < 0 THEN 1 ELSE 0 END) as negative_count,'
            .' COALESCE(SUM(CASE WHEN '.self::BALANCE.' < 0 THEN '.self::BALANCE.' ELSE 0 END), 0) as negative_total,'
            .' SUM(CASE WHEN b.is_active = ? THEN 1 ELSE 0 END) as suspended,'
            ." SUM(CASE WHEN b.is_active = ? AND {$available} > 0 THEN 1 ELSE 0 END) as suspended_but_funded",
            [$stamp, $stamp, $stamp, false, false],
        )->first();

        // Restaurants with no STORED pricing version are not unpriced: the order path stores the platform terms for them at their
        // first order. Only when those platform terms themselves cannot be resolved is the price genuinely unavailable.
        $noStored = (clone $this->cohort())->whereRaw($approved)->whereNotExists($this->pricingInForce('b.id', $stamp))->count();
        $platform = $this->platformTerms($now);
        $recorded = $this->cohort()->join('business_commercial_access_states as s', 's.business_id', '=', 'b.id')
            ->selectRaw('s.state as state, COUNT(*) as n')->groupBy('s.state')->pluck('n', 'state')->all();
        $incidents = DB::table('commercial_finance_incidents')->selectRaw(
            'SUM(CASE WHEN cleared_at IS NULL AND acknowledged_at IS NULL THEN 1 ELSE 0 END) as open_count,'
            .' SUM(CASE WHEN cleared_at IS NULL AND acknowledged_at IS NOT NULL THEN 1 ELSE 0 END) as acknowledged_count,'
            .' SUM(CASE WHEN cleared_at IS NOT NULL AND resolved_at IS NULL THEN 1 ELSE 0 END) as cleared_unresolved_count,'
            .' SUM(CASE WHEN resolved_at IS NOT NULL THEN 1 ELSE 0 END) as resolved_count'
        )->first();
        $topUps = WalletTopUp::withoutGlobalScopes()->where('status', WalletTopUp::STATUS_PENDING)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(amount_minor), 0) as total, MIN(submitted_at) as oldest')->first();
        $expiredAddons = (clone $this->cohort())
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('business_addon_purchases as p')->whereColumn('p.business_id', 'b.id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('business_addon_purchases as p')->whereColumn('p.business_id', 'b.id')
                ->where('p.period_starts_at', '<=', $stamp)->where('p.period_ends_at', '>', $stamp))
            ->count();
        $settings = $this->lifecycle->settings();
        $tracked = array_sum(array_map('intval', $recorded));

        return [
            'generated_at' => $now->toIso8601String(),
            'lifecycle' => ['mode' => $settings->mode(), 'tracking' => $settings->tracking(), 'enforcing' => $settings->enforcing(), 'grace_configured' => $settings->graceHours() !== null],
            'cohorts' => [
                'payg_total' => (int) $row->total,
                'legacy_weekly' => (int) DB::table('businesses as b')->whereNull('b.deleted_at')
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('business_billing_modes as m')->whereColumn('m.business_id', 'b.id')->where('m.mode', BusinessBillingMode::MODE_PREPAID))->count(),
                'trial_active' => (int) $row->trial_active, 'trial_ended' => (int) $row->trial_ended, 'no_trial_dates' => (int) $row->no_trial_dates,
                'no_available_after_trial' => (int) $row->no_available_after_trial,
                'suspended' => (int) $row->suspended,
            ],
            'wallet_health' => ['negative_count' => (int) $row->negative_count, 'negative_total_minor' => (int) $row->negative_total],
            'access_states_recorded' => [
                'healthy' => (int) ($recorded['healthy'] ?? 0), 'grace' => (int) ($recorded['grace'] ?? 0), 'paused' => (int) ($recorded['paused'] ?? 0),
                'not_tracked' => max(0, (int) $row->total - $tracked),
            ],
            'incidents' => [
                'open' => (int) $incidents->open_count, 'acknowledged' => (int) $incidents->acknowledged_count,
                'cleared_unresolved' => (int) $incidents->cleared_unresolved_count, 'resolved' => (int) $incidents->resolved_count,
                'outstanding' => (int) $incidents->open_count + (int) $incidents->acknowledged_count,
            ],
            'topups_pending' => ['count' => (int) $topUps->n, 'total_minor' => (int) $topUps->total, 'oldest_submitted_at' => $topUps->oldest ? CarbonImmutable::parse($topUps->oldest)->toIso8601String() : null],
            'platform_pricing' => $platform,
            'anomalies' => [
                'no_stored_pricing' => $noStored,
                'pricing_unavailable' => $platform['available'] ? 0 : $noStored,
                'ledger_mismatch' => count($this->mismatchedBusinessIds()),
                'ledger_mismatch_deleted' => count($this->mismatchedBusinessIds(null, true)),
                'negative_balance' => (int) $row->negative_count,
                'suspended_but_funded' => (int) $row->suspended_but_funded,
                'expired_addons' => $expiredAddons,
            ],
        ];
    }

    /**
     * @param  array{search?: ?string, cohort?: ?string, sort?: ?string, direction?: ?string, per_page?: ?int, page?: ?int}  $filters
     */
    public function restaurants(array $filters): LengthAwarePaginator
    {
        return $this->snapshot(fn () => $this->buildRestaurants($filters));
    }

    /** @param  array<string, mixed>  $filters */
    private function buildRestaurants(array $filters): LengthAwarePaginator
    {
        $now = CarbonImmutable::now();
        $stamp = $now->toDateTimeString();
        $query = $this->cohort()->select([
            'b.id', 'b.name', 'b.slug', 'b.timezone', 'b.approval_status', 'b.is_active', 'b.trial_ends_at',
            DB::raw(self::BALANCE.' as balance_minor'), DB::raw(self::RESERVED.' as reserved_minor'),
        ]);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            // '!' is the LIKE escape character: a backslash escape is mis-scanned by PDO's pgsql placeholder parser (a `\'` is read as an
            // escaped quote and the next `?` is swallowed), which only shows on PostgreSQL.
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $query->where(fn (Builder $q) => $q->whereRaw("LOWER(b.name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(b.slug) LIKE ? ESCAPE '!'", [$term]));
        }
        $this->applyCohort($query, (string) ($filters['cohort'] ?? 'all'), $stamp);

        $direction = ($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        match ($filters['sort'] ?? 'name') {
            'balance' => $query->orderByRaw(self::BALANCE." {$direction}"),
            'available' => $query->orderByRaw('('.self::BALANCE.' - '.self::RESERVED.") {$direction}"),
            'trial_ends_at' => $query->orderByRaw("b.trial_ends_at {$direction}"),
            default => $query->orderBy('b.name', $direction),
        };
        $query->orderBy('b.id');

        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($filters['per_page'] ?? 25)));
        $page = $query->paginate($perPage, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        $ids = collect($page->items())->pluck('id')->map(fn ($id) => (string) $id)->all();
        $models = Business::withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy(fn (Business $b) => (string) $b->id);
        $pending = WalletTopUp::withoutGlobalScopes()->whereIn('business_id', $ids)->where('status', WalletTopUp::STATUS_PENDING)
            ->selectRaw('business_id, COUNT(*) as n, COALESCE(SUM(amount_minor), 0) as total')->groupBy('business_id')->get()->keyBy(fn ($r) => (string) $r->business_id);
        $incidents = CommercialFinanceIncident::query()->whereIn('business_id', $ids)->whereNull('resolved_at')->orderBy('opened_at')->get()
            ->groupBy(fn (CommercialFinanceIncident $i) => (string) $i->business_id)->map->last();
        $mismatched = array_flip($this->mismatchedBusinessIds($ids));
        $platform = $this->platformTerms($now);
        $priced = array_flip(DB::table('business_billing_pricing_versions as v')->whereIn('v.business_id', $ids)->where('v.effective_from', '<=', $stamp)
            ->where(fn ($q) => $q->whereNull('v.effective_until')->orWhere('v.effective_until', '>', $stamp))->distinct()->pluck('v.business_id')->map(fn ($id) => (string) $id)->all());

        $page->setCollection($page->getCollection()->map(function ($row) use ($models, $pending, $incidents, $mismatched, $priced, $platform, $now): array {
            $id = (string) $row->id;
            $model = $models[$id] ?? null;
            $balance = (int) $row->balance_minor;
            $reserved = (int) $row->reserved_minor;
            $available = $balance - $reserved;
            $endsAt = $model?->trial_ends_at;
            $trialState = $endsAt === null ? 'none' : ($now->lessThan($endsAt) ? 'active' : 'ended');
            $incident = $incidents[$id] ?? null;
            $approved = $row->approval_status === null || $row->approval_status === 'approved';
            $anomalies = $this->anomalies(
                negative: $balance < 0, mismatch: isset($mismatched[$id]), noStoredPricing: $approved && ! isset($priced[$id]), pricingUnavailable: $approved && ! isset($priced[$id]) && ! $platform['available'],
                suspendedButFunded: ! (bool) $row->is_active && $available > 0, outstandingIncident: $incident !== null && $incident->outstanding(),
            );
            $current = $model ? $this->terms->terms($model, $now) : null;
            $afterTrial = $model && $trialState === 'active' ? $this->terms->terms($model, CarbonImmutable::instance($endsAt)) : null;

            return [
                'id' => $id, 'name' => $row->name, 'slug' => $row->slug, 'timezone' => $row->timezone,
                'approval_status' => $row->approval_status ?? 'approved', 'is_active' => (bool) $row->is_active,
                'trial' => ['state' => $trialState, 'ends_at' => $endsAt?->toIso8601String()],
                'wallet' => ['balance_minor' => $balance, 'reserved_minor' => $reserved, 'available_minor' => $available],
                'pending_topups' => ['count' => (int) ($pending[$id]->n ?? 0), 'total_minor' => (int) ($pending[$id]->total ?? 0)],
                'commission' => ['current_basis_points' => $current['rate_basis_points'] ?? null, 'after_trial_basis_points' => $afterTrial['rate_basis_points'] ?? null],
                'access' => $model ? $this->lifecycle->decide($model)->toAdminArray() : null,
                'incident' => $incident ? ['id' => (string) $incident->id, 'status' => $incident->status(), 'opened_at' => $incident->opened_at?->toIso8601String()] : null,
                'anomalies' => $anomalies,
            ];
        }));

        return $page;
    }

    /** One restaurant's financial position, explained from the ledger. @return array<string, mixed> */
    public function detail(Business $business): array
    {
        return $this->snapshot(fn () => $this->buildDetail($business));
    }

    /** @return array<string, mixed> */
    private function buildDetail(Business $business): array
    {
        $id = (string) $business->id;
        $now = CarbonImmutable::now();
        $endsAt = $business->trial_ends_at;
        $trialActive = $endsAt !== null && $now->lessThan($endsAt);
        $metadata = is_array($business->metadata) ? $business->metadata : [];
        $isPrepaid = DB::table('business_billing_modes')->where('business_id', $id)->where('mode', BusinessBillingMode::MODE_PREPAID)->exists();

        $groups = WalletTransaction::withoutGlobalScopes()->where('business_id', $id)
            ->selectRaw('type, source_type, COUNT(*) as n, COALESCE(SUM(amount_minor), 0) as amount, COALESCE(SUM(balance_delta_minor), 0) as bal, COALESCE(SUM(reserved_delta_minor), 0) as res')
            ->groupBy('type', 'source_type')->get();
        $sum = fn (string $type, string $source, string $field = 'amount'): int => (int) $groups->where('type', $type)->where('source_type', $source)->sum($field);
        $holds = WalletReservation::withoutGlobalScopes()->where('business_id', $id)->where('status', WalletReservation::STATUS_ACTIVE)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(amount_minor), 0) as total')->first();
        $topUps = WalletTopUp::withoutGlobalScopes()->where('business_id', $id)->selectRaw('status, COUNT(*) as n, COALESCE(SUM(amount_minor), 0) as total, MIN(submitted_at) as oldest')->groupBy('status')->get()->keyBy('status');
        $topUp = fn (string $status): array => ['count' => (int) ($topUps[$status]->n ?? 0), 'total_minor' => (int) ($topUps[$status]->total ?? 0)];
        $pendingOldest = $topUps[WalletTopUp::STATUS_PENDING]->oldest ?? null;
        $incidents = CommercialFinanceIncident::query()->where('business_id', $id)->orderByDesc('opened_at')->get();
        $summary = $this->wallet->summary($id);
        $integrity = $this->wallet->verifyIntegrity($id);
        $derivedBalance = (int) $groups->sum('bal');
        $derivedReserved = (int) $groups->sum('res');
        $matchesWallet = $derivedBalance === $summary['balance_minor'] && $derivedReserved === $summary['reserved_minor'];
        $approvedBusiness = $business->approval_status === null || $business->approval_status === 'approved';
        $stamp = $now->toDateTimeString();
        // The canonical resolver decides what would price the restaurant's next order (a stored version, or the platform terms).
        try {
            $effective = $isPrepaid ? $this->pricingResolver->previewFor($business, $now) : null;
        } catch (\Throwable) {
            $effective = null;
        }
        $priced = DB::table('business_billing_pricing_versions as v')->where('v.business_id', $id)->where('v.effective_from', '<=', $stamp)
            ->where(fn ($q) => $q->whereNull('v.effective_until')->orWhere('v.effective_until', '>', $stamp))->exists();

        return [
            'generated_at' => $now->toIso8601String(),
            'business' => [
                'id' => $id, 'name' => $business->name, 'slug' => $business->slug, 'timezone' => $business->timezone ?: 'Asia/Karachi',
                'approval_status' => $business->approval_status ?? 'approved', 'is_active' => (bool) $business->is_active,
                'suspension' => ! $business->is_active ? [
                    'reason' => $metadata['suspension_reason'] ?? null, 'notes' => $metadata['suspension_notes'] ?? null, 'suspended_at' => $metadata['suspended_at'] ?? null,
                ] : null,
            ],
            'billing_mode' => $isPrepaid ? BusinessBillingMode::MODE_PREPAID : BusinessBillingMode::MODE_LEGACY,
            'is_prepaid' => $isPrepaid,
            'trial' => ['state' => $endsAt === null ? 'none' : ($trialActive ? 'active' : 'ended'), 'started_at' => $business->trial_started_at?->toIso8601String(), 'ends_at' => $endsAt?->toIso8601String()],
            'wallet' => $summary,
            'pricing' => ['stored_version_in_force' => $priced, 'effective' => $effective === null ? null : ['source' => $effective->pricing_source, 'stored' => $effective->exists, 'rate_basis_points' => (int) $effective->rate_basis_points]],
            'ledger' => [
                'entries' => (int) $groups->sum('n'),
                'derived_balance_minor' => $derivedBalance, 'derived_reserved_minor' => $derivedReserved,
                'breakdown' => [
                    'topup_credits_minor' => $sum('credit', WalletService::SOURCE_TOPUP),
                    'topup_reversals_minor' => $sum('reversal', WalletService::SOURCE_TOPUP),
                    'commission_debits_minor' => $sum('debit', WalletService::SOURCE_ORDER),
                    'commission_refunds_minor' => $sum('reversal', WalletService::SOURCE_ORDER),
                    'addon_debits_minor' => $sum('debit', WalletService::SOURCE_ADDON),
                    'addon_refunds_minor' => $sum('reversal', WalletService::SOURCE_ADDON),
                ],
                'active_holds' => ['count' => (int) $holds->n, 'total_minor' => (int) $holds->total],
                'integrity' => $integrity,
                'matches_wallet' => $matchesWallet,
            ],
            'anomalies' => $this->anomalies(
                negative: $summary['balance_minor'] < 0, mismatch: ! $integrity['ok'] || ! $matchesWallet, noStoredPricing: $isPrepaid && $approvedBusiness && ! $priced,
                pricingUnavailable: $isPrepaid && $approvedBusiness && ! $priced && (! $this->platformTerms($now)['available'] || $effective === null),
                suspendedButFunded: ! $business->is_active && $summary['available_minor'] > 0, outstandingIncident: $incidents->contains(fn (CommercialFinanceIncident $i) => $i->outstanding()),
            ),
            'topups' => [
                'pending' => $topUp(WalletTopUp::STATUS_PENDING) + ['oldest_submitted_at' => $pendingOldest ? CarbonImmutable::parse($pendingOldest)->toIso8601String() : null],
                'verified' => $topUp(WalletTopUp::STATUS_VERIFIED), 'rejected' => $topUp(WalletTopUp::STATUS_REJECTED), 'reversed' => $topUp(WalletTopUp::STATUS_REVERSED),
            ],
            'commission' => ['current' => $this->terms->terms($business, $now), 'after_trial' => $trialActive ? $this->terms->terms($business, CarbonImmutable::instance($endsAt)) : null],
            'access' => $this->lifecycle->decide($business)->toAdminArray(),
            'incidents' => [
                'total' => $incidents->count(), 'outstanding' => $incidents->filter(fn (CommercialFinanceIncident $i) => $i->outstanding())->count(),
                'latest' => $incidents->first()?->toAdminArray(),
            ],
        ];
    }

    /**
     * Wallets whose columns disagree with their immutable ledger: the same three invariants as WalletService::verifyIntegrity(),
     * as one aggregate. Only restaurants of the PAYG cohort (not deleted) unless $deleted asks for the soft-deleted ones, which are
     * reported separately. @param  list<string>|null  $onlyBusinessIds  @return list<string> business ids
     */
    public function mismatchedBusinessIds(?array $onlyBusinessIds = null, bool $deleted = false): array
    {
        $ledger = DB::table('wallet_transactions')->selectRaw('wallet_id, SUM(balance_delta_minor) as b, SUM(reserved_delta_minor) as r')->groupBy('wallet_id');
        $holds = DB::table('wallet_reservations')->where('status', WalletReservation::STATUS_ACTIVE)->selectRaw('wallet_id, SUM(amount_minor) as a')->groupBy('wallet_id');
        $query = DB::table('business_wallets as w')
            ->leftJoinSub($ledger, 't', 't.wallet_id', '=', 'w.id')
            ->leftJoinSub($holds, 'h', 'h.wallet_id', '=', 'w.id')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('business_billing_modes as m')->whereColumn('m.business_id', 'w.business_id')->where('m.mode', BusinessBillingMode::MODE_PREPAID))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('businesses as bb')->whereColumn('bb.id', 'w.business_id')->when($deleted, fn ($d) => $d->whereNotNull('bb.deleted_at'), fn ($d) => $d->whereNull('bb.deleted_at')))
            ->where(fn ($q) => $q->whereRaw('w.balance_minor <> COALESCE(t.b, 0)')->orWhereRaw('w.reserved_minor <> COALESCE(t.r, 0)')->orWhereRaw('w.reserved_minor <> COALESCE(h.a, 0)'));
        if ($onlyBusinessIds !== null) {
            if ($onlyBusinessIds === []) {
                return [];
            }
            $query->whereIn('w.business_id', $onlyBusinessIds);
        }

        return $query->pluck('w.business_id')->map(fn ($id) => (string) $id)->all();
    }

    // --------------------------------------------------------------------------------------------------------------

    /**
     * Runs a report in ONE consistent snapshot. A report reads a wallet row, ledger sums, holds and top-ups in several statements;
     * without a snapshot a payment landing between two of them would make the wallet and the ledger disagree for a moment and the
     * report would raise a false "ledger mismatch". On PostgreSQL the reads run in a REPEATABLE READ transaction, so every figure is
     * from the same instant. Already inside a transaction (a caller's, or a test's), the caller's snapshot is used; other engines
     * (the SQLite test database) run the reads as they are, since they have no concurrent writers there.
     *
     * @template T
     *
     * @param  \Closure(): T  $reads
     * @return T
     */
    private function snapshot(\Closure $reads): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() > 0) {
            return $reads();
        }

        return $connection->transaction(function () use ($connection, $reads) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            return $reads();
        });
    }

    /** The PAYG cohort: restaurants (not deleted) with a prepaid billing mode, with their wallet row if they have one. */
    private function cohort(): Builder
    {
        return DB::table('businesses as b')
            ->leftJoin('business_wallets as w', 'w.business_id', '=', 'b.id')
            ->whereNull('b.deleted_at')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('business_billing_modes as m')->whereColumn('m.business_id', 'b.id')->where('m.mode', BusinessBillingMode::MODE_PREPAID));
    }

    private function applyCohort(Builder $query, string $cohort, string $stamp): void
    {
        $available = '('.self::BALANCE.' - '.self::RESERVED.')';
        match ($cohort) {
            'trial' => $query->whereNotNull('b.trial_ends_at')->where('b.trial_ends_at', '>', $stamp),
            'post_trial' => $query->whereNotNull('b.trial_ends_at')->where('b.trial_ends_at', '<=', $stamp),
            'no_available' => $query->whereNotNull('b.trial_ends_at')->where('b.trial_ends_at', '<=', $stamp)->whereRaw("{$available} <= 0"),
            'negative' => $query->whereRaw(self::BALANCE.' < 0'),
            'grace', 'paused' => $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('business_commercial_access_states as s')->whereColumn('s.business_id', 'b.id')->where('s.state', $cohort)),
            'suspended' => $query->where('b.is_active', false),
            'incident' => $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('commercial_finance_incidents as i')->whereColumn('i.business_id', 'b.id')->whereNull('i.resolved_at')),
            'mismatch' => $query->whereIn('b.id', $this->mismatchedBusinessIds() ?: ['00000000-0000-0000-0000-000000000000']),
            'no_stored_pricing' => $query->whereRaw("(b.approval_status IS NULL OR b.approval_status = 'approved')")->whereNotExists($this->pricingInForce('b.id', $stamp)),
            // Only genuinely unavailable when the platform terms cannot be resolved; otherwise no restaurant is in this group.
            'pricing_unavailable' => $this->platformTerms(CarbonImmutable::now())['available']
                ? $query->whereRaw('1 = 0')
                : $query->whereRaw("(b.approval_status IS NULL OR b.approval_status = 'approved')")->whereNotExists($this->pricingInForce('b.id', $stamp)),
            default => null,
        };
    }

    /**
     * The anomaly codes that apply, in a fixed order. One definition for the list rows and the restaurant detail.
     *
     * @return list<string>
     */
    private function anomalies(bool $negative, bool $mismatch, bool $noStoredPricing, bool $pricingUnavailable, bool $suspendedButFunded, bool $outstandingIncident): array
    {
        return array_keys(array_filter([
            'negative_balance' => $negative, 'ledger_mismatch' => $mismatch, 'no_stored_pricing' => $noStoredPricing, 'pricing_unavailable' => $pricingUnavailable,
            'suspended_but_funded' => $suspendedButFunded, 'outstanding_incident' => $outstandingIncident,
        ]));
    }

    /**
     * The platform PAYG terms that price a restaurant with no stored version, read through the canonical settings service. Not
     * available means they cannot be resolved, which is the only case where such a restaurant cannot be priced.
     *
     * @return array{available: bool, version: ?int, commission_basis_points: ?int, source: ?string}
     */
    private function platformTerms(CarbonImmutable $at): array
    {
        try {
            $terms = $this->paygSettings->effectiveAt($at);
            if ($terms->commissionBasisPoints < 0 || $terms->commissionBasisPoints > 10000) {
                throw new \UnexpectedValueException('commission out of range');
            }

            return ['available' => true, 'version' => $terms->version, 'commission_basis_points' => $terms->commissionBasisPoints, 'source' => $terms->id === null ? 'built_in_default' : 'superadmin'];
        } catch (\Throwable) {
            return ['available' => false, 'version' => null, 'commission_basis_points' => null, 'source' => null];
        }
    }

    /** A sub-select: the restaurant has a stored pricing version in force at the instant. */
    private function pricingInForce(string $businessColumn, string $stamp): \Closure
    {
        return fn ($q) => $q->select(DB::raw(1))->from('business_billing_pricing_versions as v')->whereColumn('v.business_id', $businessColumn)
            ->where('v.effective_from', '<=', $stamp)->where(fn ($p) => $p->whereNull('v.effective_until')->orWhere('v.effective_until', '>', $stamp));
    }
}
