import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { Skeleton } from '../../../../components/ui/skeleton';
import { apiClient } from '../../../../api/http';
import { formatDateTime, mapSubscriptionError, money, type SubscriptionErrorInfo } from './subscriptionLogic';
import { useServicingDisabled } from './servicingStore';
import { ActionError, SERVICING_OFF_HINT } from './SubscriptionUi';

const BASE = '/superadmin/subscription-billing/upgrade-requests';

interface PlanFacts { version_id: string; name: string; price_minor: number; features: string[] }
export interface UpgradeRequestRow {
  id: string; status: 'pending' | 'approved' | 'declined' | 'withdrawn'; feature: string; note: string | null; resolution_note: string | null;
  created_at: string | null; resolved_at: string | null;
  restaurant: { id: string; name: string | null; slug: string | null; city: string | null };
  current_plan: PlanFacts | null; requested_plan: PlanFacts | null; price_delta_minor: number | null;
  scheduled_effective_start: string | null; activated: boolean; subscription_scheduled_for: string | null;
}

export const upgradeRequestsApi = {
  list: async (status: string): Promise<UpgradeRequestRow[]> => (await apiClient<{ data: UpgradeRequestRow[] }>(`${BASE}?status=${encodeURIComponent(status)}`)).data,
  approve: async (id: string, note: string) => (await apiClient<{ data: { scheduled_effective_start: string } }>(`${BASE}/${encodeURIComponent(id)}/approve`, { method: 'POST', body: JSON.stringify({ note }) })).data,
  reject: async (id: string, note: string) => (await apiClient<{ data: { status: string } }>(`${BASE}/${encodeURIComponent(id)}/reject`, { method: 'POST', body: JSON.stringify({ note }) })).data,
};

const STATUS_LABEL: Record<UpgradeRequestRow['status'], string> = { pending: 'Pending', approved: 'Approved', declined: 'Rejected', withdrawn: 'Withdrawn by restaurant' };
const FEATURE_LABEL: Record<string, string> = {
  table_ordering: 'Table & QR ordering', website_customization: 'Website customization', public_storefront: 'Public restaurant page', web_ordering: 'Online ordering',
  ai_bot: 'WhatsApp AI assistant', order_placement: 'WhatsApp AI ordering', whatsapp_gateway: 'WhatsApp inbox', meta_cloud_api: 'WhatsApp connection',
  knowledge_faqs: 'Knowledge and FAQs', menu_flyer_processing: 'Menu flyers', menu_image_import: 'Menu import from image', analytics: 'Analytics', plan_change: 'A different plan',
};
const fieldCls = 'mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm';

/** What happens to the plan after approval: the existing scheduled plan change, never an immediate switch. */
function activationText(r: UpgradeRequestRow): string {
  if (r.status !== 'approved') return '—';
  if (r.activated) return 'Active now';
  const when = r.subscription_scheduled_for ?? r.scheduled_effective_start;
  return when ? `Scheduled for ${formatDateTime(when)}` : 'Scheduled';
}

function DecisionDialog({ row, mode, onClose }: { row: UpgradeRequestRow; mode: 'approve' | 'reject'; onClose: () => void }) {
  const queryClient = useQueryClient();
  const servicingOff = useServicingDisabled();
  const [note, setNote] = useState('');
  const [error, setError] = useState<SubscriptionErrorInfo | null>(null);
  const decide = useMutation<unknown, unknown, void>({
    mutationFn: () => (mode === 'approve' ? upgradeRequestsApi.approve(row.id, note.trim()) : upgradeRequestsApi.reject(row.id, note.trim())),
    onSuccess: async () => { await queryClient.invalidateQueries({ queryKey: ['upgrade-requests'] }); onClose(); },
    onError: (e) => setError(mapSubscriptionError(e)),
  });
  const can = note.trim().length >= 3 && !decide.isPending && !servicingOff;
  return (
    <Dialog open onOpenChange={(o) => { if (!o) onClose(); }}>
      <DialogContent data-testid="upgrade-decision-dialog">
        <DialogHeader>
          <DialogTitle>{mode === 'approve' ? 'Approve and schedule the plan change' : 'Reject the request'}</DialogTitle>
          <DialogDescription>
            {mode === 'approve'
              ? `${row.restaurant.name ?? 'This restaurant'} moves from ${row.current_plan?.name ?? 'its plan'} to ${row.requested_plan?.name ?? 'the requested plan'} at the next renewal boundary after the notice period. Nothing is charged now; the new price appears on the renewal invoice.`
              : 'The restaurant keeps its plan. Your reason is shown to the owner.'}
          </DialogDescription>
        </DialogHeader>
        <label className="block text-sm font-medium text-ink" htmlFor="upgrade-note">Reason
          <textarea id="upgrade-note" value={note} onChange={(e) => setNote(e.target.value)} rows={3} maxLength={500} className={fieldCls} />
        </label>
        {servicingOff && <p className="text-sm text-ink-muted">{SERVICING_OFF_HINT}</p>}
        <ActionError error={error} />
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={!can} onClick={() => { setError(null); decide.mutate(); }} data-testid="upgrade-decision-confirm">{mode === 'approve' ? 'Approve and schedule' : 'Reject'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** SuperAdmin queue of restaurants asking for a plan that unlocks a feature (Phase 7). */
export function UpgradeRequestsPanel() {
  const [view, setView] = useState<'pending' | 'all'>('pending');
  const [dialog, setDialog] = useState<{ row: UpgradeRequestRow; mode: 'approve' | 'reject' } | null>(null);
  const list = useQuery({ queryKey: ['upgrade-requests', view], queryFn: () => upgradeRequestsApi.list(view), staleTime: 15_000 });
  const rows = list.data ?? [];

  return (
    <div className="space-y-3" data-testid="upgrade-requests">
      <div role="group" aria-label="Upgrade request status" className="inline-flex rounded-lg border border-line p-0.5">
        {([['pending', 'Pending'], ['all', 'All requests']] as const).map(([v, label]) => (
          <button key={v} type="button" aria-pressed={view === v} onClick={() => setView(v)} data-testid={`upgrade-view-${v}`}
            className={`min-h-9 rounded-md px-3 text-sm font-medium ${view === v ? 'bg-slate-900 text-white' : 'text-ink hover:bg-counter'}`}>{label}</button>
        ))}
      </div>
      {list.isLoading && <Skeleton className="h-24 w-full" />}
      {list.isError && <p role="alert" className="text-sm text-danger">Upgrade requests could not be loaded.</p>}
      {!list.isLoading && !list.isError && rows.length === 0 && <p className="text-sm text-ink-muted" data-testid="upgrade-empty">{view === 'pending' ? 'No pending upgrade requests.' : 'No upgrade requests yet.'}</p>}
      <ul className="space-y-3">
        {rows.map((r) => (
          <li key={r.id} className="space-y-2 rounded-lg border border-line p-4" data-testid="upgrade-row" data-request-id={r.id}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <p className="text-base font-semibold text-ink">{r.restaurant.name ?? r.restaurant.id.slice(0, 8)}</p>
                <p className="text-sm text-ink-muted">{[r.restaurant.slug, r.restaurant.city].filter(Boolean).join(' · ')} · asked {formatDateTime(r.created_at)}</p>
              </div>
              <Badge variant={r.status === 'pending' ? 'warning' : r.status === 'approved' ? 'success' : 'neutral'}>{STATUS_LABEL[r.status]}</Badge>
            </div>
            <dl className="grid gap-2 text-sm sm:grid-cols-3">
              <div><dt className="text-ink-muted">Wants</dt><dd className="font-medium text-ink">{FEATURE_LABEL[r.feature] ?? r.feature}</dd></div>
              <div><dt className="text-ink-muted">Current plan</dt><dd className="text-ink" data-testid="upgrade-current">{r.current_plan ? `${r.current_plan.name} · ${money(r.current_plan.price_minor)}` : '—'}</dd></div>
              <div><dt className="text-ink-muted">Requested plan</dt><dd className="text-ink" data-testid="upgrade-requested">{r.requested_plan ? `${r.requested_plan.name} · ${money(r.requested_plan.price_minor)}` : '—'}{r.price_delta_minor !== null && <span className="block text-xs text-ink-muted">{r.price_delta_minor >= 0 ? '+' : '−'}{money(Math.abs(r.price_delta_minor))} per month</span>}</dd></div>
            </dl>
            {r.note && <p className="text-sm text-ink">“{r.note}”</p>}
            {r.status !== 'pending' && (
              <p className="text-sm text-ink-muted" data-testid="upgrade-outcome">
                {r.status === 'approved' ? `Activation: ${activationText(r)}` : r.resolution_note ? `Reason: ${r.resolution_note}` : ''}
                {r.status === 'approved' && r.resolution_note ? ` · ${r.resolution_note}` : ''}
              </p>
            )}
            {r.status === 'pending' && (
              <div className="flex flex-wrap gap-2">
                <Button className="h-11" onClick={() => setDialog({ row: r, mode: 'approve' })} data-testid="upgrade-approve">Approve and schedule</Button>
                <Button variant="outline" className="h-11" onClick={() => setDialog({ row: r, mode: 'reject' })} data-testid="upgrade-reject">Reject</Button>
              </div>
            )}
          </li>
        ))}
      </ul>
      {dialog && <DecisionDialog row={dialog.row} mode={dialog.mode} onClose={() => setDialog(null)} />}
    </div>
  );
}
