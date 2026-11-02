import { useEffect, useState } from 'react';
import { PlanChangePreview, PlanChangeRecord, PlanVersion, subscriptionBillingAdminApi } from '../api/subscriptionBillingAdminApi';

interface Props { businessId: string; businessName: string; onClose: () => void; onComplete: () => Promise<void> | void }
const money = (minor: number, currency: string) => `${currency} ${(minor / 100).toLocaleString('en-PK', { minimumFractionDigits: 2 })}`;
const date = (value: string | null, timezone: string) => value ? `${new Date(value).toLocaleString('en-PK', { timeZone: timezone })} (${timezone})` : '—';

export function PlanChangeDialog({ businessId, businessName, onClose, onComplete }: Props) {
  const [plans, setPlans] = useState<PlanVersion[]>([]);
  const [pending, setPending] = useState<PlanChangeRecord | null>(null);
  const [target, setTarget] = useState('');
  const [reason, setReason] = useState('');
  const [preview, setPreview] = useState<PlanChangePreview | null>(null);
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  useEffect(() => {
    let live = true;
    Promise.all([subscriptionBillingAdminApi.plans(), subscriptionBillingAdminApi.pendingPlanChange(businessId)])
      .then(([available, change]) => { if (live) { setPlans(available); setPending(change); } })
      .catch(err => { if (live) setError(err instanceof Error ? err.message : 'Unable to load plan options.'); });
    return () => { live = false; };
  }, [businessId]);
  const refresh = async () => { setPending(await subscriptionBillingAdminApi.pendingPlanChange(businessId)); await onComplete(); };
  const requestPreview = async () => {
    if (!target) return;
    setBusy(true); setError(''); setPreview(null); setSuccess('');
    try { setPreview(await subscriptionBillingAdminApi.previewPlanChange(businessId, target)); }
    catch (err) { setError(err instanceof Error ? err.message : 'Preview failed.'); }
    finally { setBusy(false); }
  };
  const confirm = async () => {
    if (!preview?.financially_safe || !target || !reason.trim()) return;
    setBusy(true); setError('');
    try { await subscriptionBillingAdminApi.confirmPlanChange(businessId, { target_version_id: target, reason: reason.trim(), idempotency_key: key, state_version: preview.state_version }); setSuccess('Plan change scheduled.'); setPreview(null); await refresh(); }
    catch (err) { setError(err instanceof Error ? err.message : 'Scheduling failed. Refresh preview.'); setPreview(null); }
    finally { setBusy(false); }
  };
  const cancel = async () => {
    if (!pending || !reason.trim()) return;
    setBusy(true); setError('');
    try { await subscriptionBillingAdminApi.cancelPlanChange(businessId, pending.id, reason.trim()); setSuccess('Scheduled change cancelled.'); setKey(crypto.randomUUID()); await refresh(); }
    catch (err) { setError(err instanceof Error ? err.message : 'Cancellation blocked.'); }
    finally { setBusy(false); }
  };
  return <div role="dialog" aria-modal="true" aria-label="Change Monthly plan" className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"><div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white p-6 shadow-xl space-y-4">
    <div className="flex items-center justify-between"><div><h2 className="text-lg font-bold">Change Monthly plan</h2><p className="text-sm text-slate-500">{businessName}</p></div><button onClick={onClose} aria-label="Close">×</button></div>
    {pending ? <div className="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm"><strong>Scheduled change</strong><p>Target: {plans.find(p => p.version_id === pending.to_version_id)?.name ?? pending.to_version_id}</p><p>Effective boundary: {date(pending.effective_at, pending.business_timezone)}</p><p>Current plan stays active until verified renewal and the boundary.</p></div> : <><label className="block text-sm">Target published plan<select className="mt-1 w-full rounded border p-2" value={target} onChange={e => { setTarget(e.target.value); setPreview(null); setKey(crypto.randomUUID()); }}><option value="">Select a plan</option>{plans.filter(p => p.plan_active && p.plan_public).map(p => <option key={p.version_id} value={p.version_id}>{p.name} · v{p.version} · {money(p.price_minor, p.currency)}</option>)}</select></label><button className="rounded border px-3 py-2 text-sm" disabled={busy || !target} onClick={requestPreview}>Preview change</button></>}
    {preview && <div className="space-y-2 rounded-lg border p-3 text-sm"><p>Current: {preview.current_plan?.name} · {preview.current_plan && money(preview.current_plan.price_minor, preview.current_plan.currency)} · {preview.current_plan?.staff_limit} seats</p><p>New: {preview.target_plan?.name} · {preview.target_plan && money(preview.target_plan.price_minor, preview.target_plan.currency)} · {preview.target_plan?.staff_limit} seats</p><p>Active staff: {preview.active_staff}; above new limit: {preview.staff_over_target_limit ?? 0}</p><p>Features gained: {preview.features_gained.join(', ') || 'None'}</p><p>Features lost: {preview.features_lost.join(', ') || 'None'}</p><p>Effective after verified renewal at {date(preview.effective_at, preview.business_timezone)}</p>{preview.blocking_reason && <p className="text-red-700">{preview.blocking_reason}</p>}</div>}
    <label className="block text-sm">Admin reason<textarea className="mt-1 w-full rounded border p-2" value={reason} onChange={e => setReason(e.target.value)} maxLength={500} /></label>
    {busy && <p role="status" className="text-sm text-slate-600">Working…</p>}{error && <p role="alert" className="text-sm text-red-700">{error}</p>}{success && <p role="status" className="text-sm text-green-700">{success}</p>}
    {pending ? <button className="rounded border px-3 py-2 text-sm" disabled={busy || !reason.trim()} onClick={cancel}>Cancel pending change</button> : <button className="rounded bg-brand-primary px-3 py-2 text-sm text-white disabled:opacity-50" disabled={busy || !preview?.financially_safe || !reason.trim()} onClick={confirm}>Schedule change</button>}
  </div></div>;
}
