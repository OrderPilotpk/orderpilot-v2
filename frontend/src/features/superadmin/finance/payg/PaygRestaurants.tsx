import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import { Search } from 'lucide-react';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import { prepaidAdminApi, type PaygCohort, type PaygSort } from '../../api/prepaidAdminApi';
import { RestaurantBillingDetailSheet } from '../RestaurantBillingDetailSheet';
import { COHORT_OPTIONS, accessText, anomalyInfo, incidentStatusInfo, rateText, trialText } from './paygDisplay';
import { Empty, ErrorBox, LoadingBlock, Pager, Pill } from './paygUi';

const SORTS: Array<{ value: PaygSort; label: string }> = [
  { value: 'name', label: 'Name' }, { value: 'balance', label: 'Wallet balance' }, { value: 'available', label: 'Available funds' }, { value: 'trial_ends_at', label: 'Trial end' },
];
const COHORT_VALUES = COHORT_OPTIONS.map((o) => o.value);

/**
 * Phase 9 — PAYG restaurants: a filtered, paginated list of the pay-as-you-go cohort. The filters live in the URL (so a view can be
 * shared and survives a refresh) and a row opens the SAME restaurant detail sheet the weekly billing list uses; its "PAYG" tab
 * explains the wallet from the ledger. All figures come from the server's single read model.
 */
export function PaygRestaurants() {
  const [params, setParams] = useSearchParams();
  const rawCohort = params.get('pcohort') as PaygCohort | null;
  const cohort: PaygCohort = rawCohort && COHORT_VALUES.includes(rawCohort) ? rawCohort : 'all';
  const rawSort = params.get('psort') as PaygSort | null;
  const sort: PaygSort = rawSort && SORTS.some((s) => s.value === rawSort) ? rawSort : 'name';
  const direction = params.get('pdir') === 'desc' ? 'desc' : 'asc';
  const page = Math.max(1, Number.parseInt(params.get('ppage') ?? '1', 10) || 1);
  const urlSearch = params.get('pq') ?? '';
  const [typed, setTyped] = useState(urlSearch);
  useEffect(() => setTyped(urlSearch), [urlSearch]);
  // The search box waits for a pause in typing before it changes the URL (and so the query).
  useEffect(() => {
    if (typed === urlSearch) return undefined;
    const id = window.setTimeout(() => update({ pq: typed.trim() || null, ppage: null }), 350);
    return () => window.clearTimeout(id);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [typed]);

  const update = (changes: Record<string, string | null>) => {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value === null || value === '') next.delete(key);
      else next.set(key, value);
    }
    setParams(next, { replace: true });
  };

  const list = useQuery({
    queryKey: ['payg-restaurants', { search: urlSearch, cohort, sort, direction, page }],
    queryFn: () => prepaidAdminApi.restaurants({ search: urlSearch, cohort, sort, direction, page }),
    placeholderData: (previous) => previous,
  });
  const selectedId = params.get('business_id');
  const open = (id: string) => update({ business_id: id, detail_tab: params.get('detail_tab') ?? 'payg' });
  const close = () => update({ business_id: null, detail_tab: null });
  const rows = list.data?.data ?? [];
  const hint = COHORT_OPTIONS.find((o) => o.value === cohort)?.hint;

  return (
    <div className="space-y-4" data-testid="payg-restaurants">
      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4">
        <label className="flex min-w-[14rem] flex-1 flex-col text-xs font-medium text-slate-600">
          Search by name or address
          <span className="relative mt-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-slate-400" aria-hidden="true" />
            <input
              type="search" value={typed} onChange={(e) => setTyped(e.target.value)} maxLength={100} placeholder="Restaurant name"
              className="h-9 w-full rounded-lg border border-slate-200 bg-white pl-8 pr-3 text-sm" data-testid="payg-search"
            />
          </span>
        </label>
        <label className="flex flex-col text-xs font-medium text-slate-600">
          Group
          <select value={cohort} onChange={(e) => update({ pcohort: e.target.value === 'all' ? null : e.target.value, ppage: null })} className="mt-1 h-9 rounded-lg border border-slate-200 bg-white px-2 text-sm" data-testid="payg-cohort">
            {COHORT_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
        </label>
        <label className="flex flex-col text-xs font-medium text-slate-600">
          Sort by
          <select value={sort} onChange={(e) => update({ psort: e.target.value === 'name' ? null : e.target.value, ppage: null })} className="mt-1 h-9 rounded-lg border border-slate-200 bg-white px-2 text-sm" data-testid="payg-sort">
            {SORTS.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </select>
        </label>
        <button type="button" onClick={() => update({ pdir: direction === 'asc' ? 'desc' : null, ppage: null })} className="h-9 rounded-lg border border-slate-200 px-3 text-xs font-medium text-slate-700" aria-label={`Sort direction: ${direction === 'asc' ? 'ascending' : 'descending'}. Change`} data-testid="payg-direction">
          {direction === 'asc' ? 'Ascending ↑' : 'Descending ↓'}
        </button>
      </div>
      {hint && cohort !== 'all' && <p className="text-xs text-slate-500" data-testid="cohort-hint">{hint}</p>}

      {list.isLoading ? <LoadingBlock label="Loading restaurants…" />
        : list.isError ? <ErrorBox message="The restaurant list could not be loaded." onRetry={() => list.refetch()} />
          : rows.length === 0 ? <Empty testId="payg-empty">{urlSearch || cohort !== 'all' ? 'No PAYG restaurant matches these filters.' : 'No restaurant is on pay-as-you-go yet.'}</Empty>
            : (
              <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table className="w-full text-left text-xs max-md:block md:min-w-[60rem]" data-testid="payg-table">
                  <caption className="sr-only">PAYG restaurants</caption>
                  <thead className="bg-slate-50 text-slate-500 max-md:sr-only">
                    <tr>
                      {['Restaurant', 'Trial', 'Wallet', 'Commission', 'Commercial access', 'Incident', 'Needs attention'].map((h) => <th key={h} scope="col" className="px-3 py-2 font-semibold">{h}</th>)}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 max-md:block">
                    {rows.map((row) => {
                      const access = accessText(row.access);
                      return (
                        <tr key={row.id} className="hover:bg-slate-50 max-md:block max-md:space-y-2 max-md:p-3" data-testid="payg-row" data-id={row.id}>
                          <td data-label="Restaurant" className="px-3 py-2 max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden">
                            <button type="button" className="text-left font-semibold text-emerald-700 hover:underline" onClick={() => open(row.id)} aria-label={`Open ${row.name}`}>{row.name}</button>
                            <div className="font-mono text-[11px] text-slate-500">{row.slug}</div>
                            {!row.is_active && <Pill tone="danger">Suspended</Pill>}
                            {row.approval_status !== 'approved' && <Pill tone="warn">{row.approval_status}</Pill>}
                          </td>
                          <td data-label="Trial" className="px-3 py-2 text-slate-700 max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden">{trialText(row.trial, row.timezone)}</td>
                          <td data-label="Wallet" className="px-3 py-2 tabular-nums max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden">
                            <div data-testid="row-balance"><span className="text-slate-500">Balance </span><span className="whitespace-nowrap">{formatPkrMinor(row.wallet.balance_minor)}</span></div>
                            <div><span className="text-slate-500">Held </span><span className="whitespace-nowrap">{formatPkrMinor(row.wallet.reserved_minor)}</span></div>
                            <div className={row.wallet.available_minor < 0 ? 'font-semibold text-rose-700' : ''} data-testid="row-available"><span className="text-slate-500">Available </span><span className="whitespace-nowrap">{formatPkrMinor(row.wallet.available_minor)}</span></div>
                            {row.pending_topups.count > 0 && <div className="text-amber-700">{row.pending_topups.count} claim{row.pending_topups.count === 1 ? '' : 's'} pending ({formatPkrMinor(row.pending_topups.total_minor)})</div>}
                          </td>
                          <td data-label="Commission" className="px-3 py-2 text-slate-700 max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden" data-testid="row-rate">{rateText(row)}</td>
                          <td data-label="Commercial access" className="px-3 py-2 max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden">
                            <Pill tone={access.tone}>{access.label}</Pill>
                            {access.note && <div className="mt-1 text-[11px] text-slate-500">{access.note}</div>}
                          </td>
                          <td data-label="Incident" className="px-3 py-2 max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden">{row.incident ? <Pill tone={incidentStatusInfo(row.incident.status).tone}>{incidentStatusInfo(row.incident.status).label}</Pill> : <span className="text-slate-400">—</span>}</td>
                          <td data-label="Needs attention" className="px-3 py-2 max-md:block max-md:px-0 max-md:py-1 before:mb-0.5 before:block before:text-[11px] before:font-medium before:uppercase before:tracking-wide before:text-slate-500 before:content-[attr(data-label)] md:before:hidden">
                            <div className="flex flex-wrap gap-1">
                              {row.anomalies.length === 0 ? <span className="text-slate-400">—</span> : row.anomalies.map((a) => <Pill key={a} tone={anomalyInfo(a).tone} title={anomalyInfo(a).explain}>{anomalyInfo(a).label}</Pill>)}
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
      {list.data && <Pager meta={list.data.meta} onPage={(p) => update({ ppage: p === 1 ? null : String(p) })} label="PAYG restaurants pages" />}

      <RestaurantBillingDetailSheet businessId={selectedId} onClose={close} />
    </div>
  );
}
