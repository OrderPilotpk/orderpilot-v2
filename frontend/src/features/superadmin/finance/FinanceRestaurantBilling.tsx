import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowUpDown, Building2, Search } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { directoryBodyClass, directoryCellClass, directoryHeadClass, directoryRowClass, directoryTableClass } from './directoryUi';
import { restaurantProfilePath } from './financeRoutes';
import { Empty, ErrorBox, LoadingBlock, Pager, Pill } from './payg/paygUi';

type Show = 'all' | 'amount_due' | 'overdue';
const SORTS: Array<[string, string]> = [['name', 'Name'], ['amount_due', 'Amount due'], ['overdue', 'Overdue'], ['outstanding', 'Outstanding']];

/**
 * Restaurants on LEGACY weekly billing (the commercial billing list). Money here is what the restaurant owes on finalized weekly bills;
 * period activity (orders, sales, fees) lives on the restaurant's profile page, not in this directory. Server-side paging and filters.
 */
export function LegacyRestaurantsList() {
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const [search, setSearch] = useState('');
  const [debounced, setDebounced] = useState('');
  const [billingStatus, setBillingStatus] = useState('');
  const [pricing, setPricing] = useState('');
  // Links from the Overview carry `balance=overdue` / `amount_due`.
  const [show, setShow] = useState<Show>(() => (params.get('balance') === 'overdue' ? 'overdue' : params.get('balance') === 'amount_due' ? 'amount_due' : 'all'));
  const [sort, setSort] = useState('name');
  const [direction, setDirection] = useState<'asc' | 'desc'>('asc');
  const [page, setPage] = useState(1);

  useEffect(() => {
    const timer = setTimeout(() => { setDebounced(search.trim()); setPage(1); }, 350);
    return () => clearTimeout(timer);
  }, [search]);

  const filters = useMemo(() => ({
    page, per_page: 15, search: debounced || undefined, billing_status: billingStatus || undefined, pricing: pricing || undefined,
    amount_due_only: show === 'amount_due' ? true : undefined, overdue_only: show === 'overdue' ? true : undefined, sort, direction,
  }), [page, debounced, billingStatus, pricing, show, sort, direction]);

  const list = useQuery({ queryKey: ['admin-commercial-businesses', filters], queryFn: () => commercialBillingAdminApi.businesses(filters) });
  const rows = list.data?.data ?? [];
  const filtered = Boolean(debounced || billingStatus || pricing || show !== 'all');
  const reset = (apply: () => void) => { apply(); setPage(1); };
  const clearAll = () => { setSearch(''); setDebounced(''); setBillingStatus(''); setPricing(''); setShow('all'); setPage(1); };
  const open = (id: string) => navigate(restaurantProfilePath(id));
  const select = 'h-9 rounded-lg border border-slate-200 bg-white px-2 text-sm text-slate-700';

  return (
    <div className="space-y-4" data-testid="legacy-restaurants">
      <div className="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-white p-3">
        <div className="relative min-w-52 flex-1">
          <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" aria-hidden="true" />
          <Input value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search restaurants" placeholder="Search restaurant name or slug" className="h-9 pl-9 text-sm" />
        </div>
        <select aria-label="Show" value={show} onChange={(e) => reset(() => setShow(e.target.value as Show))} className={select}>
          <option value="all">All restaurants</option>
          <option value="amount_due">Has amount due</option>
          <option value="overdue">Needs attention: overdue</option>
        </select>
        <select aria-label="Billing status" value={billingStatus} onChange={(e) => reset(() => setBillingStatus(e.target.value))} className={select}>
          <option value="">Any billing status</option>
          <option value="active">Billing active</option>
          <option value="paused">Billing paused</option>
        </select>
        <select aria-label="Pricing" value={pricing} onChange={(e) => reset(() => setPricing(e.target.value))} className={select}>
          <option value="">Any pricing</option>
          <option value="configured">Fee rate set</option>
          <option value="missing">Fee rate not set</option>
        </select>
        <select aria-label="Sort by" value={sort} onChange={(e) => reset(() => { setSort(e.target.value); setDirection(e.target.value === 'name' ? 'asc' : 'desc'); })} className={select}>
          {SORTS.map(([value, label]) => <option key={value} value={value}>Sort: {label}</option>)}
        </select>
        <Button type="button" size="sm" variant="outline" onClick={() => reset(() => setDirection(direction === 'asc' ? 'desc' : 'asc'))} className="h-9 text-xs" aria-label={`Sort direction: ${direction === 'asc' ? 'ascending' : 'descending'}`}>
          <ArrowUpDown className="mr-1 h-3.5 w-3.5" /> {direction === 'asc' ? 'A→Z' : 'Z→A'}
        </Button>
        {filtered && <Button type="button" size="sm" variant="ghost" onClick={clearAll} className="h-9 text-xs" data-testid="legacy-clear-filters">Clear filters</Button>}
      </div>

      {list.isLoading ? <LoadingBlock label="Loading restaurants…" />
        : list.isError ? <ErrorBox message="Restaurants could not be loaded." onRetry={() => list.refetch()} />
          : rows.length === 0 ? (
            <Empty testId="legacy-empty">
              <Building2 className="mx-auto mb-2 h-8 w-8 text-slate-300" aria-hidden="true" />
              {filtered ? 'No legacy weekly restaurant matches these filters.' : 'No restaurant is on legacy weekly billing.'}
            </Empty>
          ) : (
            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
              <table className={directoryTableClass} data-testid="restaurant-billing-table">
                <caption className="sr-only">Restaurants on legacy weekly billing</caption>
                <thead className={directoryHeadClass}>
                  <tr>{['Restaurant', 'Billing model', 'Status', 'Fee rate', 'Amount due', 'Needs attention', ''].map((h, i) => <th key={i} scope="col" className="px-3 py-2.5 font-semibold">{h || <span className="sr-only">Open</span>}</th>)}</tr>
                </thead>
                <tbody className={directoryBodyClass}>
                  {rows.map((biz) => {
                    const due = biz.receivables?.amount_due;
                    const overdue = biz.receivables?.overdue;
                    return (
                      <tr key={biz.id} className={directoryRowClass} onClick={() => open(biz.id)} data-testid={`restaurant-row-${biz.id}`}>
                        <td data-label="Restaurant" className={directoryCellClass}>
                          <button type="button" className="text-left font-semibold text-slate-900 hover:text-emerald-700 hover:underline" onClick={(e) => { e.stopPropagation(); open(biz.id); }}>{biz.name}</button>
                          <div className="font-mono text-[11px] text-slate-400">{biz.slug}</div>
                        </td>
                        <td data-label="Billing model" className={directoryCellClass}><Pill tone="neutral">Legacy weekly</Pill></td>
                        <td data-label="Status" className={directoryCellClass}>{biz.billing_status === 'active' ? <Pill tone="ok">Billing active</Pill> : <Pill tone="neutral">Billing paused</Pill>}</td>
                        <td data-label="Fee rate" className={`${directoryCellClass} font-medium text-slate-800`}>{biz.current_rate?.percent ?? <span className="font-normal text-amber-700">Not set</span>}</td>
                        <td data-label="Amount due" className={`${directoryCellClass} tabular-nums font-semibold text-slate-900`}>{due && due.minor > 0 ? due.formatted : <span className="font-normal text-slate-400">Nothing due</span>}</td>
                        <td data-label="Needs attention" className={directoryCellClass}>
                          <div className="flex flex-wrap gap-1">
                            {overdue && overdue.minor > 0 && <Pill tone="danger">Overdue {overdue.formatted}</Pill>}
                            {!biz.current_rate && <Pill tone="warn">Fee rate not set</Pill>}
                            {!(overdue && overdue.minor > 0) && biz.current_rate && <span className="text-slate-300">—</span>}
                          </div>
                        </td>
                        <td data-label="" className={`${directoryCellClass} xl:text-right`}>
                          <Button type="button" size="sm" variant="outline" onClick={(e) => { e.stopPropagation(); open(biz.id); }} className="h-8 text-xs" aria-label={`Open ${biz.name}`}>Open</Button>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
      {list.data && <Pager meta={list.data.meta} onPage={setPage} label="Legacy restaurants pages" />}
    </div>
  );
}
