import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { AlertCircle, Eye, Loader2, RefreshCw, Search } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { getFinancePeriodRange } from './financePeriod';
import { restaurantProfilePath } from './financeRoutes';
import { WeeklyBillDetailDialog } from './WeeklyBillDetailDialog';

/**
 * Every weekly bill of the legacy weekly-billing cohort in one table (server-paginated, filtered by period, bill status and payment
 * status). Read-only: it only opens the existing bill detail. The period is a UTC calendar month, current or previous.
 */
export function LegacyWeeklyBills() {
  const [offset, setOffset] = useState<'current' | 'previous'>('current');
  const range = useMemo(() => getFinancePeriodRange(offset), [offset]);
  const [search, setSearch] = useState('');
  const [debounced, setDebounced] = useState('');
  const [status, setStatus] = useState('');
  const [collection, setCollection] = useState('');
  const [page, setPage] = useState(1);
  const [target, setTarget] = useState<{ businessId: string; statementId: string } | null>(null);

  useEffect(() => {
    const timer = setTimeout(() => { setDebounced(search.trim()); setPage(1); }, 400);
    return () => clearTimeout(timer);
  }, [search]);
  useEffect(() => { setPage(1); }, [offset, status, collection]);

  const list = useQuery({
    queryKey: ['admin-commercial-all-weekly-bills', page, debounced, status, collection, range.period_start, range.period_end],
    queryFn: () => commercialBillingAdminApi.allStatements({
      page, per_page: 15, search: debounced || undefined, status: status || undefined, collection_status: collection || undefined,
      period_start: range.period_start, period_end: range.period_end,
    }),
  });
  const detail = useQuery({
    queryKey: ['admin-commercial-statement-detail', target?.businessId, target?.statementId],
    queryFn: () => commercialBillingAdminApi.statement(target!.businessId, target!.statementId),
    enabled: !!target,
  });

  const rows = list.data?.data ?? [];
  const meta = list.data?.meta;
  const filtered = !!(debounced || status || collection);

  return (
    <div className="space-y-3" data-testid="legacy-weekly-bills">
      <div className="flex flex-wrap items-center gap-2 rounded-2xl border bg-white p-3">
        <div role="group" aria-label="Bill period (UTC month)" className="inline-flex rounded-lg border border-slate-200 p-0.5">
          {([['current', 'This month'], ['previous', 'Last month']] as const).map(([value, label]) => (
            <button key={value} type="button" aria-pressed={offset === value} onClick={() => setOffset(value)}
              className={`rounded-md px-3 py-1.5 text-sm font-medium ${offset === value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}>{label}</button>
          ))}
        </div>
        <div className="relative min-w-44 flex-1">
          <Search className="absolute left-3 top-3 h-4 w-4 text-slate-400" />
          <Input aria-label="Search weekly bills" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Bill number" className="pl-9" data-testid="global-bills-search" />
        </div>
        <select aria-label="Filter by bill status" value={status} onChange={(e) => setStatus(e.target.value)} className="rounded-xl border px-3 py-2 text-sm" data-testid="global-bills-status-filter">
          <option value="">All bill statuses</option><option value="open">Open</option><option value="finalized">Finalized</option>
        </select>
        <select aria-label="Filter by payment status" value={collection} onChange={(e) => setCollection(e.target.value)} className="rounded-xl border px-3 py-2 text-sm" data-testid="global-bills-payment-filter">
          <option value="">All payment statuses</option><option value="unpaid">Unpaid</option><option value="partial">Partial</option><option value="paid">Paid</option>
        </select>
        {meta && <Badge variant="secondary" className="text-xs">{meta.total} bills · {range.label}</Badge>}
      </div>

      <section className="overflow-x-auto rounded-2xl border bg-white">
        <table className="w-full min-w-[820px] text-left text-sm" data-testid="global-weekly-bills-table">
          <thead className="bg-slate-50 text-xs text-slate-500">
            <tr>{['Bill #', 'Restaurant', 'Week', 'Bill status', 'Payment', 'Amount due', 'Remaining', ''].map((h, i) => <th key={i} className={`p-3 font-semibold ${i >= 5 && i < 7 ? 'text-right' : ''}`}>{h}</th>)}</tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {list.isLoading ? (
              <tr><td colSpan={8} className="p-8 text-center text-slate-500"><Loader2 className="mx-auto h-5 w-5 animate-spin" aria-label="Loading weekly bills" /></td></tr>
            ) : list.isError ? (
              <tr><td colSpan={8} className="p-8 text-center text-rose-600">
                <AlertCircle className="mx-auto mb-2 h-5 w-5" /><p className="font-semibold">Unable to load weekly bills.</p>
                <Button type="button" size="sm" variant="outline" onClick={() => list.refetch()} className="mt-2 text-xs"><RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry</Button>
              </td></tr>
            ) : rows.length === 0 ? (
              <tr><td colSpan={8} className="p-8 text-center text-slate-500">{filtered ? 'No weekly bills match these filters.' : `No weekly bills were created in ${range.label}.`}</td></tr>
            ) : rows.map((bill) => (
              <tr key={bill.id} className="hover:bg-slate-50/80" data-testid="weekly-bill-row">
                <td className="p-3 font-semibold text-slate-900">{bill.statement_number}</td>
                <td className="p-3">{bill.business?.id
                  ? <Link className="font-medium text-slate-900 hover:text-emerald-600 hover:underline" to={restaurantProfilePath(bill.business.id, 'activity')}>{bill.business.name}</Link>
                  : <span className="text-slate-400">Unavailable</span>}</td>
                <td className="p-3 text-slate-600">{bill.period?.start ? new Date(bill.period.start).toLocaleDateString() : '—'} – {bill.period?.end ? new Date(bill.period.end).toLocaleDateString() : '—'}</td>
                <td className="p-3"><Badge variant="outline" className={bill.statement_status === 'finalized' ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'border-blue-300 bg-blue-50 text-blue-700'}>{bill.statement_status === 'finalized' ? 'Finalized' : 'Open'}</Badge></td>
                <td className="p-3"><Badge variant="outline" className={bill.collection_status === 'paid' ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : bill.collection_status === 'partial' ? 'border-amber-300 bg-amber-50 text-amber-700' : 'border-rose-300 bg-rose-50 text-rose-700'}>{bill.collection_status === 'paid' ? 'Paid' : bill.collection_status === 'partial' ? 'Partial' : 'Unpaid'}</Badge></td>
                <td className="p-3 text-right font-medium">{bill.final_payable?.formatted || 'Rs. 0.00'}</td>
                <td className="p-3 text-right font-semibold">{bill.outstanding?.minor > 0 ? <span className="text-amber-700">{bill.outstanding.formatted}</span> : (bill.outstanding?.formatted || 'Rs. 0.00')}</td>
                <td className="p-3 text-right">
                  <Button type="button" size="sm" variant="outline" className="h-7 px-2 text-xs" disabled={!bill.business?.id}
                    onClick={() => bill.business?.id && setTarget({ businessId: bill.business.id, statementId: bill.id })}><Eye className="mr-1 h-3.5 w-3.5 text-slate-500" /> View</Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-slate-500">
          <span>Page {meta.current_page} of {meta.last_page} ({meta.total} bills)</span>
          <div className="flex gap-1.5">
            <Button type="button" size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)} className="h-7 text-xs">Previous</Button>
            <Button type="button" size="sm" variant="outline" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)} className="h-7 text-xs">Next</Button>
          </div>
        </div>
      )}
      {target && detail.data && <WeeklyBillDetailDialog statement={detail.data} onClose={() => setTarget(null)} />}
    </div>
  );
}
