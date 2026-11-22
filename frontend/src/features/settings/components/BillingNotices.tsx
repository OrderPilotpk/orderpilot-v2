import { useQuery } from '@tanstack/react-query';
import { Bell, Loader2 } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { formatInZone } from '../../../lib/billingDisplay';
import { paygNotificationsApi, paygNotificationsKey, type PaygNotice } from '../api/paygNotificationsApi';

const KIND_LABEL: Record<string, string> = {
  payg_trial_d4: 'Trial ending reminder',
  payg_trial_d2: 'Trial ending reminder',
  payg_trial_ended: 'Trial ended',
  payg_wallet_spent_50: 'Wallet funds used',
  payg_wallet_spent_90: 'Wallet funds used',
  payg_wallet_insufficient: 'Wallet below minimum',
  payg_meta_allowance_80: 'WhatsApp service messages',
  payg_meta_allowance_100: 'WhatsApp service messages',
  payg_access_grace: 'Access: grace period',
  payg_access_paused: 'Access: paused',
  payg_access_recovered: 'Access: restored',
};

const WALLET_BADGE: Record<string, { text: string; tone: string } | undefined> = {
  funded: { text: 'Minimum funds check passed', tone: 'bg-emerald-50 text-emerald-800 border-emerald-200' },
  unfunded: { text: 'Minimum funds check not met', tone: 'bg-amber-50 text-amber-900 border-amber-200' },
};

/**
 * Read-only billing notices on the Wallet & Billing page (QA T35). Owners and managers only; Laravel returns them tenant-scoped and
 * returns an EMPTY list whenever notifications are off or only being observed, so this shows exactly what the server returns and
 * never derives a notice, a date or a wallet state of its own.
 */
export function BillingNotices() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser.role) || '').toLowerCase();
  const allowed = role === 'owner' || role === 'manager';
  const notices = useQuery({ queryKey: paygNotificationsKey(workspaceId), queryFn: paygNotificationsApi.list, enabled: Boolean(workspaceId) && allowed, staleTime: 60_000 });

  if (!allowed) return null;
  // An empty list is not shown at all; loading, a failure to load and active notices are.
  if (notices.isSuccess && notices.data.length === 0) return null;
  // While loading nothing is shown (no placeholder card pushing the dashboard down); a failure to load, and active notices, are.
  if (notices.isLoading) return null;

  return (
    <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="billing-notices">
      <div className="flex items-center gap-2">
        <Bell className="w-4 h-4 text-slate-500" aria-hidden />
        <h3 className="text-sm font-semibold text-slate-900">Billing notices</h3>
      </div>
      {notices.isLoading && (
        <div className="flex items-center gap-2 text-xs text-slate-500" role="status"><Loader2 className="w-4 h-4 animate-spin" aria-hidden /> Loading notices…</div>
      )}
      {notices.isError && (
        <div className="space-y-2" role="alert">
          <p className="text-xs text-slate-700">Your notices could not be loaded.</p>
          <Button variant="outline" size="sm" onClick={() => notices.refetch()}>Try again</Button>
        </div>
      )}
      {notices.isSuccess && notices.data.length > 0 && (
        <ul className="space-y-3">
          {notices.data.map((n) => <NoticeItem key={n.id} notice={n} />)}
        </ul>
      )}
    </Card>
  );
}

function NoticeItem({ notice }: { notice: PaygNotice }) {
  const badge = WALLET_BADGE[notice.wallet_state];
  const when = formatInZone(notice.occurred_at, notice.timezone);
  return (
    <li className={`rounded-xl border p-3 space-y-1.5 ${notice.applies ? 'border-sky-200 bg-sky-50/50' : 'border-slate-200 bg-slate-50/60'}`} data-testid="billing-notice" data-kind={notice.kind}>
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-[11px] uppercase tracking-wide text-slate-500">{KIND_LABEL[notice.kind] ?? 'Billing notice'}</span>
        {!notice.applies && <span className="text-[11px] rounded-full border border-slate-200 bg-white px-2 py-0.5 text-slate-600">Earlier notice</span>}
        {badge && <span className={`text-[11px] rounded-full border px-2 py-0.5 ${badge.tone}`}>{badge.text}</span>}
      </div>
      <p className="text-sm font-medium text-slate-900">{notice.title}</p>
      <p className="text-xs leading-5 text-slate-700 whitespace-pre-line">{notice.message}</p>
      {when && <p className="text-[11px] text-slate-500">Notice date: {when}</p>}
    </li>
  );
}
