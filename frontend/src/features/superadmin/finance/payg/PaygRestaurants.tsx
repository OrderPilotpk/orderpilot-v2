import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { Search } from 'lucide-react';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import { prepaidAdminApi, type PaygCohort, type PaygSort } from '../../api/prepaidAdminApi';
import { directoryBodyClass, directoryCellClass, directoryHeadClass, directoryRowClass, directoryTableClass } from '../directoryUi';
import { restaurantProfilePath } from '../financeRoutes';
import { COHORT_OPTIONS, accessText, anomalyInfo, incidentStatusInfo, rateText, trialText } from './paygDisplay';
import { Empty, ErrorBox, LoadingBlock, Pager, Pill } from './paygUi';

const SORTS: Array<{ value: PaygSort; label: string }> = [
  { value: 'name', label: 'Name' }, { value: 'balance', label: 'Wallet balance' }, { value: 'available', label: 'Available funds' }, { value: 'trial_ends_at', label: 'Trial end' },
];
const COHORT_VALUES = COHORT_OPTIONS.map((o) => o.value);

/** The "Show" choices, grouped by what an administrator wants: everything, what needs attention, or a lifecycle stage. */
const SHOW_GROUPS: Array<{ label: string; values: PaygCohort[] }> = [
  { label: 'Needs attention', values: ['negative', 'no_available', 'mismatch', 'incident', 'pricing_unavailable', 'suspended', 'paused', 'grace'] },
  { label: 'Trial stage', values: ['trial', 'post_trial'] },
  { label: 'Other', values: ['no_stored_pricing'] },
];
const optionLabel = (value: PaygCohort) => COHORT_OPTIONS.find((o) => o.value === value)?.label ?? value;

/** An anomaly that is information, not a problem ("no stored price yet" is expected before the first order). */
const isProblem = (anomaly: string) => anomaly !== 'no_stored_pricing';

/**
 * Pay-as-you-go restaurants: the PAYG half of the Restaurants directory. Filters live in the URL (shareable, survive refresh); a row opens
 * the restaurant's full profile page. Every figure is the server's single read model; nothing here is summed across the page.
 */
export function PaygRestaurants() {
  const [params, setParams] = useSearchParams();
  const navigate = useNavigate();
  const rawCohort = params.get('pcohort') as PaygCohort | null;
  const cohort: PaygCohort = rawCohort && COHORT_VALUES.includes(rawCohort) ? rawCohort : 'all';
  const rawSort = params.get('psort') as PaygSort | null;
  const sort: PaygSort = rawSort && SORTS.some((s) => s.value === rawSort) ? rawSort : 'name';
  const direction = params.get('pdir') === 'desc' ? 'desc' : 'asc';
  const page = Math.max(1, Number.parseInt(params.get('ppage') ?? '1', 10) || 1);
  const urlSearch = params.get('pq') ?? '';
  const [typed, setTyped] = useState(urlSearch);
  useEffect(() => setTyped(urlSearch), [urlSearch]);

  const update = (changes: Record<string, string | null>) => {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value === null || value === '') next.delete(key);
      else next.set(key, value);
    }
    setParams(next, { replace: true });
  };
  // The search box waits for a pause in typing before it changes the URL (and so the query).
  useEffect(() => {
    if (typed === urlSearch) return undefined;
    const id = window.setTimeout(() => update({ pq: typed.trim() || null, ppage: null }), 350);
    return () => window.clearTimeout(id);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [typed]);

  const list = useQuery({
    queryKey: ['payg-restaurants', { search: urlSearch, cohort, sort, direction, page }],
    queryFn: () => prepaidAdminApi.restaurants({ search: urlSearch, cohort, sort, direction, page }),
  });
  const rows = list.data?.data ?? [];
  const hint = COHORT_OPTIONS.find((o) => o.value === cohort)?.hint;
  const filtered = Boolean(urlSearch || cohort !== 'all');
  const select = 'h-9 rounded-lg border border-line bg-paper px-2 text-sm text-ink';

  return (
    <div className="space-y-4" data-testid="payg-restaurants">
      <div className="flex flex-wrap items-center gap-2 rounded-xl border border-line bg-paper p-3">
        <div className="relative min-w-52 flex-1">
          <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-ink-subtle" aria-hidden="true" />
          <input
            type="search" value={typed} onChange={(e) => setTyped(e.target.value)} maxLength={100} placeholder="Search restaurant name"
            aria-label="Search restaurants" className="min-h-11 sm:min-h-0 sm:h-9 w-full rounded-lg border border-line bg-paper pl-9 pr-3 text-sm" data-testid="payg-search"
          />
        </div>
        <select aria-label="Show" value={cohort} onChange={(e) => update({ pcohort: e.target.value === 'all' ? null : e.target.value, ppage: null })} className={select} data-testid="payg-cohort">
          <option value="all">All pay-as-you-go restaurants</option>
          {SHOW_GROUPS.map((g) => (
            <optgroup key={g.label} label={g.label}>{g.values.map((v) => <option key={v} value={v}>{optionLabel(v)}</option>)}</optgroup>
          ))}
        </select>
        <select aria-label="Sort by" value={sort} onChange={(e) => update({ psort: e.target.value === 'name' ? null : e.target.value, ppage: null })} className={select} data-testid="payg-sort">
          {SORTS.map((s) => <option key={s.value} value={s.value}>Sort: {s.label}</option>)}
        </select>
        <button type="button" onClick={() => update({ pdir: direction === 'asc' ? 'desc' : null, ppage: null })} className="min-h-11 sm:min-h-0 sm:h-9 rounded-lg border border-line px-3 text-xs font-medium text-ink" aria-label={`Sort direction: ${direction === 'asc' ? 'ascending' : 'descending'}`} data-testid="payg-direction">
          {direction === 'asc' ? 'Ascending ↑' : 'Descending ↓'}
        </button>
        {filtered && (
          <button type="button" onClick={() => { setTyped(''); update({ pq: null, pcohort: null, ppage: null }); }} className="min-h-11 sm:min-h-0 sm:h-9 rounded-lg px-3 text-xs font-medium text-ink-muted hover:bg-counter" data-testid="payg-clear-filters">Clear filters</button>
        )}
      </div>
      {hint && cohort !== 'all' && <p className="text-xs text-ink-muted" data-testid="cohort-hint">{hint}</p>}

      {list.isLoading ? <LoadingBlock label="Loading restaurants…" />
        : list.isError ? <ErrorBox message="The restaurant list could not be loaded." onRetry={() => list.refetch()} />
          : rows.length === 0 ? <Empty testId="payg-empty">{filtered ? 'No pay-as-you-go restaurant matches these filters.' : 'No restaurant is on pay-as-you-go yet.'}</Empty>
            : (
              <div className="overflow-x-auto rounded-xl border border-line bg-paper">
                <table className={directoryTableClass} data-testid="payg-table">
                  <caption className="sr-only">Pay-as-you-go restaurants</caption>
                  <thead className={directoryHeadClass}>
                    <tr>
                      {['Restaurant', 'Billing model', 'Trial and status', 'Commission now', 'Wallet', 'Needs attention', ''].map((h, i) => <th key={i} scope="col" className="px-3 py-2.5 font-semibold">{h || <span className="sr-only">Open</span>}</th>)}
                    </tr>
                  </thead>
                  <tbody className={directoryBodyClass}>
                    {rows.map((row) => {
                      const access = accessText(row.access);
                      const showAccess = row.access && (row.access.state === 'grace' || row.access.state === 'paused');
                      const problems = row.anomalies.filter(isProblem);
                      const open = () => navigate(restaurantProfilePath(row.id));
                      return (
                        <tr key={row.id} className={directoryRowClass} onClick={open} data-testid="payg-row" data-id={row.id}>
                          <td data-label="Restaurant" className={directoryCellClass}>
                            <button type="button" className="text-left font-semibold text-ink hover:text-accent-strong hover:underline" onClick={(e) => { e.stopPropagation(); open(); }} aria-label={`Open ${row.name}`}>{row.name}</button>
                            <div className="font-mono text-xs text-ink-subtle">{row.slug}</div>
                          </td>
                          <td data-label="Billing model" className={directoryCellClass}><Pill tone="info">Pay-as-you-go</Pill></td>
                          <td data-label="Trial and status" className={`${directoryCellClass} text-ink`}>
                            <div>{trialText(row.trial, row.timezone)}</div>
                            <div className="mt-1 flex flex-wrap gap-1">
                              {!row.is_active && <Pill tone="danger">Suspended</Pill>}
                              {row.approval_status !== 'approved' && <Pill tone="warn">{row.approval_status}</Pill>}
                            </div>
                          </td>
                          <td data-label="Commission now" className={`${directoryCellClass} text-ink`}>{rateText(row)}</td>
                          <td data-label="Wallet" className={`${directoryCellClass} tabular-nums`}>
                            <div className="font-semibold text-ink" data-testid="row-balance">{formatPkrMinor(row.wallet.balance_minor)}</div>
                            {row.wallet.reserved_minor > 0 && <div className="text-xs text-ink-muted">{formatPkrMinor(row.wallet.reserved_minor)} held</div>}
                            {row.wallet.available_minor < 0 && <div className="text-xs font-semibold text-rose-700" data-testid="row-available">{formatPkrMinor(row.wallet.available_minor)} available</div>}
                            {row.pending_topups.count > 0 && <div className="text-xs text-warning">{row.pending_topups.count} top-up{row.pending_topups.count === 1 ? '' : 's'} to review ({formatPkrMinor(row.pending_topups.total_minor)})</div>}
                          </td>
                          <td data-label="Needs attention" className={directoryCellClass}>
                            <div className="flex flex-wrap gap-1">
                              {problems.map((a) => <Pill key={a} tone={anomalyInfo(a).tone} title={anomalyInfo(a).explain}>{anomalyInfo(a).label}</Pill>)}
                              {row.incident && <Pill tone={incidentStatusInfo(row.incident.status).tone}>Incident: {incidentStatusInfo(row.incident.status).label}</Pill>}
                              {showAccess && <Pill tone={access.tone} title={access.note ?? undefined}>Access {access.label.toLowerCase()}</Pill>}
                              {problems.length === 0 && !row.incident && !showAccess && <span className="text-ink-subtle">—</span>}
                            </div>
                          </td>
                          <td data-label="" className={`${directoryCellClass} xl:text-right`}>
                            <button type="button" onClick={(e) => { e.stopPropagation(); open(); }} className="min-h-11 sm:min-h-0 sm:h-8 rounded-lg border border-line px-3 text-xs font-medium text-ink hover:bg-counter" aria-label={`Open ${row.name} profile`}>Open</button>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
      {list.data && <Pager meta={list.data.meta} onPage={(p) => update({ ppage: p === 1 ? null : String(p) })} label="PAYG restaurants pages" />}
    </div>
  );
}
