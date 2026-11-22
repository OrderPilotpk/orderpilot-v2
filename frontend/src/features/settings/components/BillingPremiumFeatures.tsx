import { useQuery } from '@tanstack/react-query';
import { CheckCircle2, Circle, Loader2, ShieldCheck, Sparkles } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { billingSummaryApi } from '../api/billingSummaryApi';
import { formatPkrMinor } from '../api/walletBillingApi';
import { accessView, entitlementRow, formatInZone, type Tone } from '../../../lib/billingDisplay';
import { useWhatsAppConnection } from '../../../hooks/useWhatsAppConnection';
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
  const { connection } = useWhatsAppConnection();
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
  const rows = data.entitlements.map((e) => ({ ...entitlementRow(e, data.addon_purchases_enabled, data.timezone, paused), state: e.state }));
  const periods = data.addon_periods;
  const group = (...states: string[]) => rows.filter((r) => states.includes(r.state));
  const included = group('core');
  const trial = group('trial');
  const bought = group('paid_addon');
  const denied = group('administratively_denied');
  const notBought = group('not_purchased');
  const unavailable = group('unavailable');
  const labels = new Set(rows.map((r) => r.label));
  const connected = connection?.status === 'connected';

  /** Included in the plan is not the same as connected: the external WhatsApp account has its own state. */
  const connectionNote = (feature: string): string | null => {
    if (feature === 'meta_cloud_api') return connected && connection?.transport === 'meta_cloud' ? 'Your Meta WhatsApp account is connected.' : 'Included in your plan. Your Meta WhatsApp account is not connected yet.';
    if (feature === 'baileys_gateway') return connected && connection?.transport === 'baileys' ? 'Your WhatsApp Web (QR) account is connected.' : null;
    return null;
  };

  const ListRows = ({ list, testId }: { list: typeof rows; testId?: string }) => (
    <ul className="divide-y divide-slate-100" data-testid={testId}>
      {list.map((r) => (
        <li key={r.feature} className="py-2.5 flex flex-wrap items-start justify-between gap-2 text-sm" data-testid="entitlement-row" data-feature={r.feature} data-state={r.state}>
          <div className="min-w-0">
            <p className="text-slate-800">{r.name}</p>
            {connectionNote(r.feature) && <p className="text-xs text-slate-500" data-testid="connection-note">{connectionNote(r.feature)}</p>}
          </div>
          <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${PILL[r.tone]}`}>{r.label}</span>
        </li>
      ))}
    </ul>
  );

  return (
    <div className="space-y-4" data-testid="billing-premium-features">
      {included.length > 0 && (
        <Card className="p-4 sm:p-5 space-y-3" data-testid="entitlements">
          <h3 className="text-sm font-semibold text-slate-900 flex items-center gap-2"><ShieldCheck className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> Included in your plan</h3>
          <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2">
            {included.map((r) => (
              <li key={r.feature} className="flex items-start gap-2 rounded-xl border border-emerald-100 bg-emerald-50/50 px-3 py-2 text-sm text-slate-800 min-w-0" data-testid="entitlement-row" data-feature={r.feature} data-state={r.state}>
                <CheckCircle2 className="w-4 h-4 text-[#16A34A] shrink-0 mt-0.5" aria-hidden="true" />
                <span className="min-w-0">
                  <span className="block">{r.name}</span>
                  {connectionNote(r.feature) && <span className="block text-xs text-slate-500" data-testid="connection-note">{connectionNote(r.feature)}</span>}
                </span>
                <span className="sr-only">Included</span>
              </li>
            ))}
          </ul>
        </Card>
      )}

      {trial.length > 0 && (
        <Card className="p-4 sm:p-5 space-y-2" data-testid="trial-features">
          <h3 className="text-sm font-semibold text-slate-900">Included during your free trial</h3>
          <p className="text-xs text-slate-500">Free until your trial ends, then these become paid add-ons.</p>
          <ListRows list={trial} />
        </Card>
      )}

      {(bought.length > 0 || periods.length > 0) && (
        <Card className="p-4 sm:p-5 space-y-3" data-testid="addons">
          <h3 className="text-sm font-semibold text-slate-900 flex items-center gap-2"><Sparkles className="w-4 h-4" aria-hidden="true" /> Add-ons you bought</h3>
          {bought.length > 0 && <ListRows list={bought} testId="bought-features" />}
          {periods.length > 0 && (
            <ul className="divide-y divide-slate-100 text-xs text-slate-700">
              {periods.map((p) => (
                <li key={`${p.sku}-${p.period_starts_at}`} className="py-2 flex flex-wrap justify-between gap-2" data-testid="addon-period">
                  <span>{p.sku}: paid {formatPkrMinor(p.amount_minor)}, {formatInZone(p.period_starts_at, data.timezone)} – {formatInZone(p.period_ends_at, data.timezone)}</span>
                  <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${p.active ? PILL.ok : PILL.neutral}`}>{p.active ? 'Active' : 'Ended'}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}

      {denied.length > 0 && (
        <Card className="p-4 sm:p-5 space-y-2 border-rose-200" data-testid="denied-features">
          <h3 className="text-sm font-semibold text-slate-900">Turned off by OrderPilot</h3>
          <p className="text-xs text-slate-600">OrderPilot has turned these off for your restaurant. Please contact OrderPilot support.</p>
          <ListRows list={denied} />
        </Card>
      )}

      {(notBought.length > 0 || unavailable.length > 0) && (
        <details className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" data-testid="other-features">
          <summary className="cursor-pointer text-sm font-semibold text-slate-900 flex items-center gap-2"><Circle className="w-3.5 h-3.5 text-slate-400" aria-hidden="true" /> Not part of your plan right now ({notBought.length + unavailable.length})</summary>
          <div className="space-y-3 pt-3">
            {notBought.length > 0 && (
              <div data-testid="not-bought-features">
                <p className="text-xs text-slate-500 pb-1">{data.addon_purchases_enabled ? 'Add-ons you have not bought.' : 'Add-ons. Purchases are not open yet, so nothing is charged.'}</p>
                <ListRows list={notBought} />
              </div>
            )}
            {unavailable.length > 0 && (
              <div data-testid="unavailable-features">
                <p className="text-xs text-slate-500 pb-1">Not available yet. Never charged.</p>
                <ListRows list={unavailable} />
              </div>
            )}
          </div>
        </details>
      )}

      {rows.length === 0 && <p className="text-xs text-slate-600" data-testid="features-none">No features are listed for your account right now.</p>}

      {labels.size > 0 && (
        <details className="rounded-xl border border-slate-200 p-3 text-xs text-slate-600" data-testid="feature-explanations">
          <summary className="cursor-pointer font-semibold text-slate-800">What these labels mean</summary>
          <dl className="space-y-1 pt-2">
            {EXPLAIN.filter((e) => labels.has(e.label) || [...labels].some((u) => u.startsWith(e.label))).map((e) => (
              <div key={e.label} className="flex flex-wrap gap-1"><dt className="font-medium text-slate-800">{e.label}:</dt><dd>{e.text}</dd></div>
            ))}
          </dl>
        </details>
      )}
    </div>
  );
}
