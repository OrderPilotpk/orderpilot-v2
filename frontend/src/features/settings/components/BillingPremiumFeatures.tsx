import { useQuery } from '@tanstack/react-query';
import { Loader2, ShieldCheck, Sparkles } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { billingSummaryApi } from '../api/billingSummaryApi';
import { formatPkrMinor } from '../api/walletBillingApi';
import { accessView, entitlementRow, formatInZone, type Tone } from '../../../lib/billingDisplay';
import { BILLING_SUMMARY_STALE_MS, billingSummaryKey } from './PaygBillingOverview';

const PILL: Record<Tone, string> = {
  ok: 'bg-emerald-100 text-emerald-800', info: 'bg-sky-100 text-sky-800', warn: 'bg-amber-100 text-amber-900',
  danger: 'bg-rose-100 text-rose-800', neutral: 'bg-slate-100 text-slate-700',
};

/** What each state means, in the words of the existing lock screens (Phase 6). */
const EXPLAIN: Array<{ label: string; text: string }> = [
  { label: 'Included', text: 'Part of pay-as-you-go. No extra charge.' },
  { label: 'Included during your free trial', text: 'Free until your trial ends, then it becomes a paid add-on.' },
  { label: 'Paid add-on', text: 'You paid for it until the date shown. It stays yours until then, even if your wallet runs low.' },
  { label: 'Add-on — purchases are not open yet', text: 'This feature will be sold as an add-on; nothing is charged until purchases open.' },
  { label: 'Turned off by OrderPilot', text: 'OrderPilot has turned this feature off for your restaurant. Contact support.' },
  { label: 'Not available yet', text: 'Not built yet. It is never charged.' },
];

/**
 * Phase 8 — Premium features (plan §9.1 section 4; contract §5a): the canonical entitlement of every feature and the add-on
 * periods the restaurant actually bought. Display only. There is NO purchase action: no add-on SKU or price is approved and
 * purchases are disabled (contract §15.4), so nothing here can be bought or charged.
 */
export function BillingPremiumFeatures() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });

  if (summary.isLoading) {
    return <Card className="p-4 rounded-2xl border border-slate-200 bg-white text-sm text-slate-500 flex items-center gap-2"><Loader2 className="w-4 h-4 animate-spin" aria-hidden="true" /> Loading your features…</Card>;
  }
  if (summary.isError || !summary.data) {
    return (
      <Card className="p-4 rounded-2xl border border-slate-200 bg-white space-y-2" role="status" data-testid="features-error">
        <p className="text-sm text-slate-700">Your features could not be loaded. Nothing has changed on your account.</p>
        <Button variant="outline" size="sm" onClick={() => summary.refetch()}>Retry features</Button>
      </Card>
    );
  }

  const data = summary.data;
  const paused = accessView(data.commercial_access, data.timezone)?.state === 'paused';
  const rows = data.entitlements.map((e) => entitlementRow(e, data.addon_purchases_enabled, data.timezone, paused));
  const periods = data.addon_periods;

  return (
    <div className="space-y-4" data-testid="billing-premium-features">
      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="entitlements">
        <p className="text-sm font-semibold text-slate-900 flex items-center gap-2"><ShieldCheck className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> Your features</p>
        <ul className="divide-y divide-slate-100">
          {rows.map((r) => (
            <li key={r.feature} className="py-2 flex flex-wrap items-center justify-between gap-2 text-sm" data-testid="entitlement-row" data-feature={r.feature}>
              <span className="text-slate-800">{r.name}</span>
              <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${PILL[r.tone]}`}>{r.label}</span>
            </li>
          ))}
        </ul>
      </Card>

      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-2" data-testid="addons">
        <p className="text-sm font-semibold text-slate-900 flex items-center gap-2"><Sparkles className="w-4 h-4" aria-hidden="true" /> Add-ons you bought</p>
        {periods.length > 0 ? (
          <ul className="divide-y divide-slate-100 text-xs text-slate-700">
            {periods.map((p) => (
              <li key={`${p.sku}-${p.period_starts_at}`} className="py-2 flex flex-wrap justify-between gap-2" data-testid="addon-period">
                <span>{p.sku}: paid {formatPkrMinor(p.amount_minor)}, {formatInZone(p.period_starts_at, data.timezone)} – {formatInZone(p.period_ends_at, data.timezone)}</span>
                <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${p.active ? PILL.ok : PILL.neutral}`}>{p.active ? 'Active' : 'Ended'}</span>
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-xs text-slate-600">{data.addon_purchases_enabled ? 'You have not bought any add-ons.' : 'You have no add-ons. Add-on purchases are not open yet, so nothing is charged.'}</p>
        )}
      </Card>

      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-100 bg-slate-50 space-y-1.5" data-testid="feature-explanations">
        <p className="text-xs font-semibold text-slate-800">What these labels mean</p>
        <dl className="text-xs text-slate-600 space-y-1">
          {EXPLAIN.map((e) => (
            <div key={e.label} className="flex flex-wrap gap-1"><dt className="font-medium text-slate-800">{e.label}:</dt><dd>{e.text}</dd></div>
          ))}
        </dl>
      </Card>
    </div>
  );
}
