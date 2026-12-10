import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Skeleton } from '../../../../components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../../components/ui/table';
import { FinanceSectionHeader } from '../FinanceSectionHeader';
import { TopUpRestaurantPicker } from '../TopUpRestaurantPicker';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { ExceptionsPanel } from './ExceptionsPanel';
import { UpgradeRequestsPanel } from './UpgradeRequestsPanel';
import { PaymentDetailSheet } from './PaymentDetailSheet';
import { ServicingBanner } from './SubscriptionUi';
import { usePayments, useServicingStatusSync } from './subscriptionApi';
import { ageOf, formatDate, formatDateTime, mapSubscriptionError, METHOD_LABEL, money, STATUS_LABEL, STATUS_TABS, STATUS_VARIANT } from './subscriptionLogic';
import type { PaymentStatus } from './subscriptionTypes';

type View = 'payments' | 'exceptions' | 'upgrades';

/** Finance > Subscription payments: the queue SuperAdmin works through to confirm money against the bank, plus reconciliation. */
export function SubscriptionPayments() {
  const [params, setParams] = useSearchParams();
  const view: View = params.get('view') === 'exceptions' ? 'exceptions' : params.get('view') === 'upgrades' ? 'upgrades' : 'payments';
  const status = (STATUS_TABS.find((t) => t.value === params.get('status'))?.value ?? 'pending_verification') as PaymentStatus;
  const businessId = params.get('business_id') ?? undefined;
  const searchParam = params.get('search') ?? '';
  const [text, setText] = useState(searchParam);
  const [selected, setSelected] = useState<string | null>(null);
  const focus = useRestoreFocus('[data-testid="subscription-payments"]');
  const [page, setPage] = useState(1);

  useEffect(() => setText(searchParam), [searchParam]);
  useEffect(() => { const t = setTimeout(() => { if (text.trim() !== searchParam) update({ search: text.trim() || undefined }); }, 350); return () => clearTimeout(t); }, [text]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => setPage(1), [status, businessId, searchParam]);

  const update = (patch: Record<string, string | undefined>) => {
    const next = new URLSearchParams(params);
    Object.entries(patch).forEach(([k, v]) => (v ? next.set(k, v) : next.delete(k)));
    setParams(next);
  };

  useServicingStatusSync();
  const list = usePayments({ status, business_id: businessId, search: searchParam || undefined, page, per_page: 20 });
  const rows = list.data?.data ?? [];
  const meta = list.data?.meta;

  return (
    <div className="space-y-4" data-testid="subscription-payments">
      <FinanceSectionHeader title="Subscription payments" purpose="Confirm each monthly payment against the bank before a restaurant's paid period starts. The person who submitted a payment cannot verify it." />
      <ServicingBanner />
      <div role="group" aria-label="Subscription payments view" className="inline-flex rounded-lg border border-line p-0.5">
        {([['payments', 'Payments'], ['exceptions', 'Exceptions and refunds'], ['upgrades', 'Upgrade requests']] as const).map(([v, label]) => (
          <button key={v} type="button" aria-pressed={view === v} onClick={() => update({ view: v === 'payments' ? undefined : v })} data-testid={`sub-view-${v}`}
            className={`min-h-9 rounded-md px-3 text-sm font-medium ${view === v ? 'bg-slate-900 text-white' : 'text-ink hover:bg-counter'}`}>{label}</button>
        ))}
      </div>

      {view === 'upgrades' ? <UpgradeRequestsPanel /> : view === 'exceptions' ? <ExceptionsPanel /> : (
        <>
          <div className="flex flex-wrap items-end gap-3">
            <div role="group" aria-label="Payment status" className="inline-flex rounded-lg border border-line p-0.5">
              {STATUS_TABS.map((t) => (
                <button key={t.value} type="button" aria-pressed={status === t.value} onClick={() => update({ status: t.value === 'pending_verification' ? undefined : t.value })} data-testid={`status-tab-${t.value}`}
                  className={`min-h-9 rounded-md px-3 text-sm font-medium ${status === t.value ? 'bg-slate-900 text-white' : 'text-ink hover:bg-counter'}`}>{t.label}</button>
              ))}
            </div>
            <label className="block text-sm font-medium text-ink">
              <span className="sr-only">Search by bank reference</span>
              <input value={text} onChange={(e) => setText(e.target.value)} placeholder="Bank reference…" autoComplete="off" data-testid="payments-search"
                className="h-10 w-52 rounded-lg border border-line-strong bg-paper px-3 text-sm focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25" />
            </label>
            <TopUpRestaurantPicker selectedId={businessId} onPick={(id) => update({ business_id: id })} />
          </div>

          <div aria-live="polite" className="sr-only" data-testid="payments-count">{list.isSuccess ? `${meta?.total ?? rows.length} ${STATUS_LABEL[status].toLowerCase()} payments` : ''}</div>
          {list.isLoading ? <div role="status" aria-label="Loading payments" className="space-y-2" data-testid="payments-loading"><Skeleton className="h-12 w-full" /><Skeleton className="h-12 w-full" /><Skeleton className="h-12 w-full" /></div>
            : list.isError ? (
              <div role="alert" className="rounded-xl border border-danger/30 bg-danger-soft p-4 text-sm text-danger" data-testid="payments-error">
                <p>{mapSubscriptionError(list.error).message}</p><Button size="sm" variant="outline" className="mt-2" onClick={() => void list.refetch()}>Try again</Button>
              </div>
            ) : rows.length === 0 ? (
              <p className="rounded-xl border border-dashed border-line p-8 text-center text-sm text-ink-muted" data-testid="payments-empty">{status === 'pending_verification' ? 'Nothing is waiting for verification.' : `No ${STATUS_LABEL[status].toLowerCase()} payments.`}</p>
            ) : (
              <div className="overflow-x-auto rounded-xl border border-line">
                <Table data-testid="payments-table">
                  <TableHeader>
                    <TableRow><TableHead>Restaurant</TableHead><TableHead>Invoice</TableHead><TableHead>Amount</TableHead><TableHead>Reference</TableHead><TableHead>Submitted</TableHead><TableHead>Coverage</TableHead><TableHead>Age</TableHead><TableHead>Status</TableHead><TableHead><span className="sr-only">Actions</span></TableHead></TableRow>
                  </TableHeader>
                  <TableBody>
                    {rows.map((p) => (
                      <TableRow key={p.id} data-testid="payment-row" data-payment-id={p.id}>
                        <TableCell className="font-medium">{p.business_name ?? p.business_id.slice(0, 8)}</TableCell>
                        <TableCell>{p.invoice_number ?? '—'}</TableCell>
                        <TableCell>{money(p.amount_minor)}<span className="block text-xs text-ink-muted">{METHOD_LABEL[p.payment_method] ?? p.payment_method}</span></TableCell>
                        <TableCell className="max-w-40 truncate" title={p.external_reference}>{p.external_reference}</TableCell>
                        <TableCell>{formatDateTime(p.submitted_at)}<span className="block text-xs text-ink-muted">{p.submitted_by_name ?? ''}</span></TableCell>
                        <TableCell data-testid="payment-coverage">{p.activated_period ? <>{formatDate(p.activated_period.starts_at)} to {formatDate(p.activated_period.ends_at)}</> : '—'}</TableCell>
                        <TableCell>{p.status === 'pending_verification' ? ageOf(p.submitted_at) : '—'}</TableCell>
                        <TableCell><Badge variant={STATUS_VARIANT[p.status]}>{STATUS_LABEL[p.status]}</Badge>{p.rejection_code === 'cannot_activate' && <span className="mt-1 block text-xs text-warning" data-testid="row-exception-note">Held as an exception</span>}</TableCell>
                        <TableCell>
                          <Button size="sm" variant="outline" onClick={() => { focus.remember(); setSelected(p.id); }} data-testid="review-payment" aria-label={`Review payment ${p.external_reference} for ${p.business_name ?? 'restaurant'}`}>Review</Button>
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            )}
          {meta && meta.last_page > 1 && (
            <div className="flex items-center justify-between text-sm">
              <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
              <span>Page {meta.current_page} of {meta.last_page}</span>
              <Button size="sm" variant="outline" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>Next</Button>
            </div>
          )}
          <PaymentDetailSheet paymentId={selected} onClose={() => setSelected(null)} onCloseAutoFocus={focus.onCloseAutoFocus} />
        </>
      )}
    </div>
  );
}
