import { useState } from 'react';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Skeleton } from '../../../../components/ui/skeleton';
import { PlanReasonDialog } from '../plans/PlanReasonDialog';
import { usePlanCatalog } from '../plans/planApi';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { useGrants, useSubscriptionMutations } from './subscriptionApi';
import { formatDate, mapSubscriptionError, type SubscriptionErrorInfo } from './subscriptionLogic';
import { useServicingDisabled } from './servicingStore';
import { ActionError, LiveStatus, SERVICING_OFF_HINT } from './SubscriptionUi';
import type { FeatureGrant } from './subscriptionTypes';

const fieldCls = 'mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm';
const tomorrow = () => { const d = new Date(); d.setDate(d.getDate() + 1); return d.toISOString().slice(0, 10); };

/** Complimentary feature grants of one monthly restaurant: list, grant (reason and expiry required), revoke (reason required). */
export function FeatureGrantsPanel({ businessId }: { businessId: string }) {
  const grants = useGrants(businessId);
  const catalog = usePlanCatalog();
  const { createGrant, revokeGrant } = useSubscriptionMutations();
  const servicingOff = useServicingDisabled();
  const focus = useRestoreFocus('[data-testid="feature-grants"]');
  const [feature, setFeature] = useState('');
  const [expiry, setExpiry] = useState('');
  const [reason, setReason] = useState('');
  const [error, setError] = useState<SubscriptionErrorInfo | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [revoking, setRevoking] = useState<FeatureGrant | null>(null);
  const [revokeError, setRevokeError] = useState<SubscriptionErrorInfo | null>(null);

  // Only features a plan may carry and that are not opt-in; nothing unavailable is offered.
  const options = (catalog.data?.features ?? []).filter((f) => f.plan_selectable && f.class !== 'opt_in');
  const label = (key: string) => catalog.data?.features.find((f) => f.key === key)?.label ?? key;
  const expiresIso = expiry ? new Date(`${expiry}T23:59:59`).toISOString() : '';
  const canGrant = !!feature && !!expiry && reason.trim().length >= 3 && !createGrant.isPending && !servicingOff;

  const grant = async () => {
    if (!canGrant) return;
    setError(null); setDone(null);
    try {
      await createGrant.mutateAsync({ businessId, feature_key: feature, reason: reason.trim(), expires_at: expiresIso });
      setDone(`${label(feature)} granted until ${formatDate(expiresIso)}.`);
      setFeature(''); setExpiry(''); setReason('');
    } catch (e) { setError(mapSubscriptionError(e)); }
  };

  return (
    <section className="space-y-3 rounded-2xl border border-line/80 bg-paper p-5" aria-labelledby="grants-h" data-testid="feature-grants">
      <div>
        <h3 id="grants-h" className="text-base font-bold text-ink">Complimentary feature grants</h3>
        <p className="text-xs text-ink-muted">Give a monthly restaurant a feature outside its plan for a fixed time. A reason and an expiry date are required and recorded.</p>
      </div>
      <LiveStatus message={done} testId="grant-live" />
      {grants.isLoading ? <Skeleton className="h-12 w-full" />
        : grants.isError ? <p role="alert" className="text-sm text-danger" data-testid="grants-error">{mapSubscriptionError(grants.error).message}</p>
          : (grants.data ?? []).length === 0 ? <p className="text-sm text-ink-muted" data-testid="grants-empty">No grants.</p> : (
            <ul className="divide-y divide-line rounded-xl border border-line text-sm" data-testid="grant-list">
              {(grants.data ?? []).map((g) => (
                <li key={g.id} className="flex flex-wrap items-center justify-between gap-2 p-3" data-testid="grant-row" data-feature={g.feature_key}>
                  <div className="min-w-0">
                    <p className="font-semibold text-ink">{label(g.feature_key)} <Badge variant={g.active ? 'success' : 'neutral'}>{g.active ? 'Active' : g.revoked_at ? 'Revoked' : 'Expired'}</Badge></p>
                    <p className="text-xs text-ink-muted">Until {formatDate(g.expires_at)} · {g.reason}{g.revoke_reason ? ` · Revoked: ${g.revoke_reason}` : ''}</p>
                  </div>
                  {g.active && (
                    <Button size="sm" variant="outline" disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} aria-label={`Revoke ${label(g.feature_key)} grant`}
                      onClick={() => { focus.remember(); setRevokeError(null); setRevoking(g); }} data-testid="revoke-grant">Revoke…</Button>
                  )}
                </li>
              ))}
            </ul>
          )}

      <form className="grid gap-3 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); void grant(); }} aria-label="Grant a feature" data-testid="grant-form">
        <label className="block text-sm font-medium text-ink">Feature
          <select className={fieldCls} value={feature} onChange={(e) => setFeature(e.target.value)} data-testid="grant-feature" required aria-required="true">
            <option value="">{catalog.isLoading ? 'Loading features…' : 'Choose a feature'}</option>
            {options.map((f) => <option key={f.key} value={f.key}>{f.label}</option>)}
          </select>
        </label>
        <label className="block text-sm font-medium text-ink">Expires on
          <input type="date" className={fieldCls} value={expiry} min={tomorrow()} onChange={(e) => setExpiry(e.target.value)} data-testid="grant-expiry" required aria-required="true" />
        </label>
        <label className="block text-sm font-medium text-ink sm:col-span-2">Reason (required)
          <textarea className={fieldCls} rows={2} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} data-testid="grant-reason" required aria-required="true" />
        </label>
        <div className="sm:col-span-2">
          {servicingOff && <p className="mb-2 text-xs text-warning" data-testid="grant-disabled-note">{SERVICING_OFF_HINT}</p>}
          <ActionError error={error} testId="grant-error" />
          <Button type="submit" className="mt-2" disabled={!canGrant} data-testid="grant-submit">{createGrant.isPending ? 'Granting…' : 'Grant feature'}</Button>
        </div>
      </form>

      <PlanReasonDialog
        open={!!revoking} title="Revoke feature grant" description={revoking ? `${label(revoking.feature_key)} will stop being available to this restaurant unless its plan includes it.` : ''} confirmLabel="Revoke grant" destructive
        minLength={3} maxLength={500} blockedReason={servicingOff ? SERVICING_OFF_HINT : null} error={revokeError ? { message: revokeError.message, items: [] } : null} pending={revokeGrant.isPending}
        onCancel={() => setRevoking(null)} onCloseAutoFocus={focus.onCloseAutoFocus} testId="revoke-dialog"
        onConfirm={async (r) => {
          if (!revoking) return;
          setRevokeError(null);
          try { await revokeGrant.mutateAsync({ businessId, grantId: revoking.id, reason: r }); setDone(`${label(revoking.feature_key)} grant revoked.`); setRevoking(null); } catch (e) { setRevokeError(mapSubscriptionError(e)); }
        }}
      />
    </section>
  );
}
