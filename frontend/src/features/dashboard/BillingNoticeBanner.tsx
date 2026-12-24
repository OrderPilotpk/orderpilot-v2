import { Link } from 'react-router-dom';
import { Bell } from 'lucide-react';
import { useBillingNotices } from '../settings/useBillingNotices';

/**
 * Overview: one line for the newest billing notice that still applies (with "+N more" when several do) (trial ended, wallet low, access paused…), with a link to
 * Wallet & Billing. Earlier notices are not repeated here. Nothing is shown when there is no current notice, or for other roles.
 */
export function BillingNoticeBanner() {
  const { active } = useBillingNotices();
  const current = active[0];
  if (!current) return null;
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-warning/30 bg-warning-soft px-4 py-3" role="status" data-testid="home-billing-notice" data-kind={current.kind}>
      <div className="flex items-start gap-2.5">
        <Bell className="mt-0.5 h-4 w-4 shrink-0 text-warning" aria-hidden />
        <p className="text-sm font-medium text-ink">{current.title}{active.length > 1 && <span className="ml-2 text-xs font-normal text-ink-muted">+{active.length - 1} more</span>}</p>
      </div>
      <Link to="/settings?tab=billing" className="text-xs font-bold text-accent-strong hover:underline">View billing</Link>
    </div>
  );
}
