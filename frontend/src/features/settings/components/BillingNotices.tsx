import { Bell } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { formatInZone } from '../../../lib/billingDisplay';
import { type PaygNotice } from '../api/paygNotificationsApi';
import { useBillingNotices } from '../useBillingNotices';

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
  funded: { text: 'Minimum funds check passed', tone: 'bg-accent-soft text-accent-strong border-accent/30' },
  unfunded: { text: 'Minimum funds check not met', tone: 'bg-warning-soft text-warning border-warning/30' },
};

/**
 * Read-only billing notices on the Wallet & Billing page (QA T35). Owners and managers only; Laravel returns them tenant-scoped and
 * returns an EMPTY list whenever notifications are off or only being observed, so this shows exactly what the server returns and
 * never derives a notice, a date or a wallet state of its own.
 */
export function BillingNotices() {
  const { allowed, query: notices, active, earlier } = useBillingNotices();

  if (!allowed) return null;
  // An empty list is not shown at all; while loading nothing is shown (no placeholder card pushing the dashboard down).
  if (notices.isSuccess && notices.data.length === 0) return null;
  if (notices.isLoading) return null;

  return (
    <Card className="p-4 sm:p-5 rounded-2xl border border-line bg-paper space-y-3" data-testid="billing-notices">
      <div className="flex items-center gap-2">
        <Bell className="w-4 h-4 text-ink-muted" aria-hidden />
        <h3 className="text-sm font-semibold text-ink">Billing notices</h3>
      </div>
      {notices.isError && (
        <div className="space-y-2" role="alert">
          <p className="text-xs text-ink">Your notices could not be loaded.</p>
          <Button variant="outline" size="sm" onClick={() => notices.refetch()}>Try again</Button>
        </div>
      )}
      {notices.isSuccess && (
        <div className="space-y-3">
          {/* Every notice that still applies stays open; only stale ones wait behind one link. */}
          {active.length > 0 && <ul className="space-y-3">{active.map((n) => <NoticeItem key={n.id} notice={n} />)}</ul>}
          {earlier.length > 0 && (
            <details className="group" data-testid="billing-notices-earlier">
              <summary className="cursor-pointer text-xs font-medium text-ink-muted hover:text-ink">Earlier notices ({earlier.length})</summary>
              <ul className="mt-3 space-y-3">{earlier.map((n) => <NoticeItem key={n.id} notice={n} />)}</ul>
            </details>
          )}
        </div>
      )}
    </Card>
  );
}

function NoticeItem({ notice }: { notice: PaygNotice }) {
  const badge = WALLET_BADGE[notice.wallet_state];
  const when = formatInZone(notice.occurred_at, notice.timezone);
  return (
    <li className={`rounded-xl border p-3 space-y-1.5 ${notice.applies ? 'border-line bg-counter/50' : 'border-line bg-counter'}`} data-testid="billing-notice" data-kind={notice.kind}>
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-[11px] uppercase tracking-wide text-ink-muted">{KIND_LABEL[notice.kind] ?? 'Billing notice'}</span>
        {!notice.applies && <span className="text-[11px] rounded-full border border-line bg-paper px-2 py-0.5 text-ink-muted">Earlier notice</span>}
        {badge && <span className={`text-[11px] rounded-full border px-2 py-0.5 ${badge.tone}`}>{badge.text}</span>}
      </div>
      <p className="text-sm font-medium text-ink">{notice.title}</p>
      <p className="text-xs leading-5 text-ink whitespace-pre-line">{notice.message}</p>
      {when && <p className="text-[11px] text-ink-muted">Notice date: {when}</p>}
    </li>
  );
}
