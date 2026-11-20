import { useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { restaurantProfilePath } from '../financeRoutes';
import { FinanceSectionHeader } from '../FinanceSectionHeader';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { ApiError } from '../../../../api/http';
import { formatInZone } from '../../../../lib/billingDisplay';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import { prepaidAdminApi, type FinanceIncident, type IncidentQueueStatus } from '../../api/prepaidAdminApi';
import { causeLabel, incidentStatusInfo } from './paygDisplay';
import { Empty, ErrorBox, LoadingBlock, Pager, Pill } from './paygUi';

const FILTERS: Array<{ value: IncidentQueueStatus; label: string }> = [
  { value: 'unresolved', label: 'Unresolved' }, { value: 'outstanding', label: 'Wallet still negative' }, { value: 'open', label: 'Open' },
  { value: 'acknowledged', label: 'Acknowledged' }, { value: 'cleared', label: 'Cleared' }, { value: 'resolved', label: 'Resolved' },
];

/** Friendly wording for the server's incident error codes; unknown failures keep a generic message (no raw server text is trusted). */
export function incidentErrorMessage(error: unknown): string {
  const code = error instanceof ApiError ? error.code : undefined;
  switch (code) {
    case 'FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED': return 'Someone already acknowledged this incident. The queue has been refreshed.';
    case 'FINANCE_INCIDENT_ALREADY_CLEARED': return 'The wallet is no longer negative, so this incident can only be resolved now. The queue has been refreshed.';
    case 'FINANCE_INCIDENT_ALREADY_RESOLVED': return 'This incident was already resolved. The queue has been refreshed.';
    case 'FINANCE_INCIDENT_NOT_CLEARED': return 'The wallet is still negative, so the incident cannot be resolved yet. Acknowledge it instead.';
    case 'FINANCE_INCIDENT_NOT_FOUND': return 'This incident no longer exists.';
    case 'FINANCE_INCIDENT_FORBIDDEN': return 'Only a SuperAdmin can change a finance incident.';
    case 'FINANCE_INCIDENT_REASON_REQUIRED': return 'Enter a reason of 3 to 500 characters.';
    default:
      if (error instanceof ApiError && error.status === 403) return 'You are not allowed to change finance incidents.';
      if (error instanceof ApiError && error.status === 429) return 'Too many attempts. Wait a moment and try again.';
      return 'The change could not be saved. Nothing was changed; check the incident and try again.';
  }
}

type Pending = { incident: FinanceIncident; mode: 'acknowledge' | 'resolve' } | null;

/**
 * Phase 9 — negative-wallet finance incidents: the queue, and the two audited, idempotent actions. Neither action moves money;
 * "resolved" is only accepted by the server once the wallet is back at zero or above. The confirmation names the restaurant and the
 * consequence, requires a written reason, and cannot be submitted twice.
 */
export function PaygIncidents() {
  const [params, setParams] = useSearchParams();
  const raw = params.get('istatus') as IncidentQueueStatus | null;
  const status: IncidentQueueStatus = raw && FILTERS.some((f) => f.value === raw) ? raw : 'unresolved';
  const page = Math.max(1, Number.parseInt(params.get('ipage') ?? '1', 10) || 1);
  const queryClient = useQueryClient();
  const [pending, setPending] = useState<Pending>(null);
  const [text, setText] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const lock = useRef(false);
  // A dialog opened from state (not a Trigger) does not get its focus back from Radix: return it to the opener ourselves.
  const opener = useRef<HTMLElement | null>(null);
  const noticeRef = useRef<HTMLParagraphElement | null>(null);

  const set = (changes: Record<string, string | null>) => {
    const next = new URLSearchParams(params);
    for (const [k, v] of Object.entries(changes)) { if (v === null) next.delete(k); else next.set(k, v); }
    setParams(next, { replace: true });
  };

  const queue = useQuery({ queryKey: ['payg-incidents', status, page], queryFn: () => prepaidAdminApi.incidents(status, page), placeholderData: (p) => p });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['payg-incidents'] });
    void queryClient.invalidateQueries({ queryKey: ['payg-overview'] });
    void queryClient.invalidateQueries({ queryKey: ['payg-restaurants'] });
    void queryClient.invalidateQueries({ queryKey: ['payg-detail'] });
    void queryClient.invalidateQueries({ queryKey: ['payg-access'] });
  };

  const mutation = useMutation({
    mutationFn: ({ incident, mode, reason }: { incident: FinanceIncident; mode: 'acknowledge' | 'resolve'; reason: string }) =>
      mode === 'acknowledge' ? prepaidAdminApi.acknowledgeIncident(incident.id, reason) : prepaidAdminApi.resolveIncident(incident.id, reason),
    onSuccess: (result, vars) => {
      setPending(null); setText(''); setError(null);
      setNotice(result.replayed ? 'This had already been recorded; nothing changed.' : vars.mode === 'acknowledge' ? 'Incident acknowledged and audited.' : 'Incident resolved and audited.');
      refresh();
    },
    onError: (e) => { setError(incidentErrorMessage(e)); refresh(); },
    onSettled: () => { lock.current = false; },
  });

  const trimmed = text.trim();
  const valid = trimmed.length >= 3 && trimmed.length <= 500;
  const submit = () => {
    if (!pending || !valid || lock.current || mutation.isPending) return;
    lock.current = true;
    mutation.mutate({ incident: pending.incident, mode: pending.mode, reason: trimmed });
  };
  const start = (incident: FinanceIncident, mode: 'acknowledge' | 'resolve') => { opener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null; setPending({ incident, mode }); setText(''); setError(null); setNotice(null); };

  const rows = queue.data?.incidents ?? [];
  const pageMeta = queue.data ? { current_page: queue.data.pagination.page, last_page: Math.max(1, Math.ceil(queue.data.pagination.total / queue.data.pagination.per_page)), total: queue.data.pagination.total } : null;

  return (
    <div className="space-y-4" data-testid="payg-incidents">
      <FinanceSectionHeader
        title="Finance incidents"
        purpose="A wallet that went below zero opens an incident. Acknowledge it when staff know, resolve it with a reason once the wallet is back at zero or above."
        actions={<Link to="/admin/finance?section=restaurants" className="text-sm font-medium text-emerald-700 hover:underline">Back to restaurants</Link>}
      />
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div role="group" aria-label="Incident status filter" className="flex flex-wrap gap-1">
          {FILTERS.map((f) => (
            <button key={f.value} type="button" aria-pressed={status === f.value} onClick={() => set({ istatus: f.value === 'unresolved' ? null : f.value, ipage: null })}
              className={`rounded-full border px-3 py-1 text-xs font-medium ${status === f.value ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-slate-200 text-slate-600'}`}>
              {f.label}
            </button>
          ))}
        </div>
        {queue.data && <p className="text-xs text-slate-600" data-testid="outstanding-total">{queue.data.outstanding_total} outstanding (wallet still negative)</p>}
      </div>
      {notice && <p ref={noticeRef} tabIndex={-1} role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800" data-testid="incident-notice">{notice}</p>}

      {queue.isLoading ? <LoadingBlock label="Loading incidents…" />
        : queue.isError ? <ErrorBox message="The incident queue could not be loaded." onRetry={() => queue.refetch()} />
          : rows.length === 0 ? <Empty testId="incidents-empty">No finance incidents match this filter.</Empty>
            : (
              <ul className="space-y-3">
                {rows.map((i) => {
                  const info = incidentStatusInfo(i.status);
                  return (
                    <li key={i.id} className="rounded-xl border border-slate-200 bg-white p-4" data-testid="incident-row" data-status={i.status}>
                      <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                          <Link to={restaurantProfilePath(i.business_id, 'controls')} className="text-sm font-semibold text-emerald-700 hover:underline" aria-label={`Open ${i.business_name ?? 'restaurant'}`}>{i.business_name ?? 'Restaurant'}</Link>
                          <div className="mt-1 flex flex-wrap items-center gap-2"><Pill tone={info.tone}>{info.label}</Pill>{i.outstanding && <Pill tone="danger">Wallet still negative</Pill>}</div>
                          <p className="mt-1 text-xs text-slate-500">{info.explain}</p>
                        </div>
                        <div className="flex gap-2">
                          {i.status === 'open' && <Button size="sm" variant="outline" onClick={() => start(i, 'acknowledge')}>Acknowledge</Button>}
                          {i.status === 'acknowledged' && <Button size="sm" variant="outline" onClick={() => start(i, 'acknowledge')} disabled title="Already acknowledged">Acknowledged</Button>}
                          {i.status === 'cleared' && <Button size="sm" onClick={() => start(i, 'resolve')}>Resolve…</Button>}
                        </div>
                      </div>
                      <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-1 text-xs text-slate-700 md:grid-cols-4">
                        <div><dt className="text-slate-500">Opened</dt><dd>{formatInZone(i.opened_at, 'UTC')}</dd></div>
                        <div><dt className="text-slate-500">Balance when opened</dt><dd className="tabular-nums">{formatPkrMinor(i.opening_balance_minor)}</dd></div>
                        <div><dt className="text-slate-500">Balance now</dt><dd className="tabular-nums" data-testid="incident-current">{i.current_balance_minor === null || i.current_balance_minor === undefined ? '—' : formatPkrMinor(i.current_balance_minor)}</dd></div>
                        <div><dt className="text-slate-500">Caused by</dt><dd>{causeLabel(i.opening_cause, i.opening_wallet_transaction_id)}</dd></div>
                        {i.acknowledged_at && <div className="col-span-2"><dt className="text-slate-500">Acknowledged {formatInZone(i.acknowledged_at, 'UTC')}</dt><dd>{i.acknowledgement_note}</dd></div>}
                        {i.cleared_at && <div><dt className="text-slate-500">Cleared</dt><dd>{formatInZone(i.cleared_at, 'UTC')} · {causeLabel(i.clearing_cause, i.clearing_wallet_transaction_id)}</dd></div>}
                        {i.resolved_at && <div className="col-span-2"><dt className="text-slate-500">Resolved {formatInZone(i.resolved_at, 'UTC')}</dt><dd>{i.resolution_reason}</dd></div>}
                      </dl>
                    </li>
                  );
                })}
              </ul>
            )}
      {pageMeta && <Pager meta={pageMeta} onPage={(p) => set({ ipage: p === 1 ? null : String(p) })} label="Incident pages" />}

      <Dialog open={pending !== null} onOpenChange={(o) => { if (!o && !mutation.isPending) { setPending(null); setError(null); } }}>
        <DialogContent onCloseAutoFocus={(event) => {
          event.preventDefault();
          const target = opener.current;
          // The opener may be gone or disabled now (e.g. the incident was acknowledged): fall back to the result message.
          if (target && target.isConnected && !(target as HTMLButtonElement).disabled) target.focus();
          else noticeRef.current?.focus();
        }}>
          <DialogHeader>
            <DialogTitle>{pending?.mode === 'resolve' ? 'Resolve finance incident' : 'Acknowledge finance incident'}</DialogTitle>
            <DialogDescription>
              {pending?.mode === 'resolve'
                ? `Close the incident for ${pending?.incident.business_name ?? 'this restaurant'}. The wallet is back at zero or above. This is recorded in the audit history with your name and cannot be undone.`
                : `Record that staff know about the negative wallet of ${pending?.incident.business_name ?? 'this restaurant'}. This moves no money and does not clear the incident; it is recorded in the audit history with your name.`}
            </DialogDescription>
          </DialogHeader>
          <label className="block text-xs font-medium text-slate-700" htmlFor="incident-reason">{pending?.mode === 'resolve' ? 'Reason for resolving' : 'Note'} (3–500 characters)</label>
          <textarea id="incident-reason" value={text} onChange={(e) => setText(e.target.value)} maxLength={500} rows={3} className="w-full rounded-lg border border-slate-200 p-2 text-sm" data-testid="incident-reason" />
          {error && <p role="alert" className="text-xs text-rose-700" data-testid="incident-error">{error}</p>}
          <DialogFooter>
            <Button variant="outline" onClick={() => { setPending(null); setError(null); }} disabled={mutation.isPending}>Cancel</Button>
            <Button onClick={submit} disabled={!valid || mutation.isPending} data-testid="incident-confirm">{mutation.isPending ? 'Saving…' : pending?.mode === 'resolve' ? 'Resolve incident' : 'Acknowledge incident'}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
