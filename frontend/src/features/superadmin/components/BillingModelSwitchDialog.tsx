import { useEffect, useState } from 'react';
import { BillingModelSwitchPreview, PlanVersion, subscriptionBillingAdminApi } from '../api/subscriptionBillingAdminApi';
import { commercialBillingAdminApi, CommercialAuditLog } from '../api/commercialBillingAdminApi';

interface Props { businessId: string; businessName: string; currentModel: 'pay_per_order' | 'monthly_subscription'; onClose: () => void; onComplete: () => Promise<void> | void }
const money = (minor: number, currency: string) => `${currency} ${(minor / 100).toLocaleString('en-PK', { minimumFractionDigits: 2 })}`;
const label = (model: string) => model === 'pay_per_order' ? 'Pay Per Order' : 'Monthly Subscription';

export function BillingModelSwitchDialog({ businessId, businessName, currentModel, onClose, onComplete }: Props) {
  const targetModel = currentModel === 'pay_per_order' ? 'monthly_subscription' : 'pay_per_order';
  const [plans, setPlans] = useState<PlanVersion[]>([]);
  const [planVersionId, setPlanVersionId] = useState('');
  const [reason, setReason] = useState('');
  const [preview, setPreview] = useState<BillingModelSwitchPreview | null>(null);
  const [key, setKey] = useState(() => crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  const [history, setHistory] = useState<CommercialAuditLog[]>([]);
  const loadHistory = async () => {
    const page = await commercialBillingAdminApi.audit(businessId);
    setHistory(page.data.filter(record => record.action === 'billing_model_switch' || record.action === 'billing_model_switch_cancelled'));
  };
  useEffect(() => {
    loadHistory().catch(() => undefined);
  }, [businessId]);
  useEffect(() => {
    if (targetModel !== 'monthly_subscription') return;
    let live = true;
    subscriptionBillingAdminApi.plans().then(data => { if (live) setPlans(data); })
      .catch(err => { if (live) setError(err instanceof Error ? err.message : 'Unable to load plans.'); });
    return () => { live = false; };
  }, [targetModel]);
  const requestPreview = async () => {
    setBusy(true); setError(''); setPreview(null); setSuccess('');
    try { setPreview(await subscriptionBillingAdminApi.previewModelSwitch(businessId, targetModel, planVersionId || undefined)); }
    catch (err) { setError(err instanceof Error ? err.message : 'Financial preview failed.'); }
    finally { setBusy(false); }
  };
  const confirm = async () => {
    if (!preview?.financially_safe || !reason.trim()) return;
    setBusy(true); setError('');
    try {
      const result = await subscriptionBillingAdminApi.confirmModelSwitch(businessId, { target_model: targetModel, plan_version_id: planVersionId || null, reason: reason.trim(), idempotency_key: key, state_version: preview.state_version });
      setSuccess(`${label(targetModel)} switch accepted. Effective ${new Date(result.effective_at).toLocaleString('en-PK', { timeZone: preview.business_timezone })} (${preview.business_timezone}).`);
      setPreview(null);
      try { await onComplete(); await loadHistory(); }
      catch { setError('Switch succeeded, but the latest view could not refresh. Reopen this page to see current status.'); }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Switch failed. Request a fresh preview.');
      setPreview(null); setKey(crypto.randomUUID());
    } finally { setBusy(false); }
  };
  const reconcile = async () => {
    if (!preview?.ppo_cutoff?.period_start || !preview.ppo_cutoff.cutoff_exclusive || !reason.trim()) return;
    setBusy(true); setError(''); setSuccess('');
    try {
      await commercialBillingAdminApi.reconcilePpoCutoff(businessId, { period_start: preview.ppo_cutoff.period_start, cutoff: preview.ppo_cutoff.cutoff_exclusive, reason: reason.trim() });
      setPreview(await subscriptionBillingAdminApi.previewModelSwitch(businessId, targetModel, planVersionId || undefined));
      setKey(crypto.randomUUID());
      setSuccess('PPO entries reconciled. Review the updated financial preview before confirming.');
      await onComplete();
    } catch (err) { setError(err instanceof Error ? err.message : 'Reconciliation failed.'); setPreview(null); }
    finally { setBusy(false); }
  };
  return <div role="dialog" aria-modal="true" aria-label="Switch billing model" className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
    <div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white p-6 shadow-xl space-y-4">
      <div className="flex items-center justify-between"><div><h2 className="text-lg font-bold">Switch billing model</h2><p className="text-sm text-slate-500">{businessName}</p></div><button onClick={onClose} aria-label="Close">×</button></div>
      <p className="text-sm">Current: <strong>{label(currentModel)}</strong> · Target: <strong>{label(targetModel)}</strong></p>
      {targetModel === 'monthly_subscription' && <label className="block text-sm">Monthly plan<select className="mt-1 w-full rounded border p-2" value={planVersionId} onChange={e => { setPlanVersionId(e.target.value); setPreview(null); setKey(crypto.randomUUID()); }}><option value="">Select a published plan</option>{plans.filter(p => p.plan_active && p.plan_public).map(p => <option key={p.version_id} value={p.version_id}>{p.name} · v{p.version} · {money(p.price_minor, p.currency)}</option>)}</select></label>}
      <button className="rounded border px-3 py-2 text-sm" disabled={busy || (targetModel === 'monthly_subscription' && !planVersionId)} onClick={requestPreview}>Preview financial impact</button>
      {preview && <div className="space-y-2 rounded-lg border p-3 text-sm">
        <p>Effective: {preview.effective_at ? `${new Date(preview.effective_at).toLocaleString('en-PK', { timeZone: preview.business_timezone })} (${preview.business_timezone})` : preview.effective_rule}</p>
        {preview.plan_version && typeof preview.plan_version !== 'string' && <p>Selected Monthly plan: {preview.plan_version.name} · {money(preview.plan_version.price_minor, preview.plan_version.currency)} per month. Initial invoice uses this plan version.</p>}
        {preview.ppo_pricing && <p>PPO pricing: {(preview.ppo_pricing.rate_basis_points / 100).toFixed(2)}% · {preview.ppo_pricing.currency}</p>}
        {preview.ppo_cutoff && <p>PPO cutoff: {preview.ppo_cutoff.cutoff_exclusive ?? 'At confirmation'} · {preview.ppo_cutoff.candidate_order_ids?.length ?? 0} completed orders, {preview.ppo_cutoff.missing_entry_order_ids?.length ?? 0} entries to reconcile.</p>}
        {preview.ppo_cutoff && <p>Current PPO segment payable: {preview.ppo_cutoff.proposed_statement_payable_minor === null || preview.ppo_cutoff.proposed_statement_payable_minor === undefined || !preview.ppo_pricing ? 'Pending reconciliation' : money(preview.ppo_cutoff.proposed_statement_payable_minor, preview.ppo_pricing.currency)}</p>}
        <p>PPO outstanding: {preview.ppo_outstanding?.map(item => money(item.outstanding_minor, item.currency)).join(', ') || 'None'}</p>
        <p>Monthly outstanding: {preview.monthly_outstanding?.map(item => `${item.invoice_id}: ${money(item.outstanding_minor, item.currency)}`).join(', ') || 'None'}</p>
        {targetModel === 'monthly_subscription' && <p>One initial Monthly invoice will be issued. Paid access requires verified payment. No new trial is granted.</p>}
        {targetModel === 'pay_per_order' && <p>Monthly access remains until the fully paid term ends. Historical Monthly invoices remain payable.</p>}
        {preview.blocking_reasons.map((blocker, index) => <p key={index} className="text-red-700">{blocker}</p>)}
        {targetModel === 'monthly_subscription' && ((preview.ppo_cutoff?.missing_entry_order_ids?.length ?? 0) > 0 || (preview.ppo_cutoff?.unresolved_entry_order_ids?.length ?? 0) > 0) && <button className="rounded border px-3 py-2" disabled={busy || !reason.trim()} onClick={reconcile}>Reconcile PPO entries</button>}
      </div>}
      <label className="block text-sm">Reason for switching<textarea className="mt-1 w-full rounded border p-2" maxLength={500} value={reason} onChange={e => setReason(e.target.value)} /></label>
      {busy && <p role="status" className="text-sm">Working…</p>}{error && <p role="alert" className="text-sm text-red-700">{error}</p>}{success && <p role="status" className="text-sm text-green-700">{success}</p>}
      <button className="rounded bg-brand-primary px-3 py-2 text-sm text-white disabled:opacity-50" disabled={busy || !preview?.financially_safe || !reason.trim()} onClick={confirm}>Confirm switch</button>
      <div className="border-t pt-3 text-sm"><h3 className="font-semibold">Recent billing model switches</h3>
        {history.length === 0 ? <p className="text-slate-500">No recent switch recorded.</p> : history.map(record => <p key={record.id} className="mt-2 text-slate-600">{new Date(record.created_at).toLocaleString('en-PK')} · {record.action === 'billing_model_switch_cancelled' ? 'Scheduled switch cancelled after payment reversal' : 'Switch confirmed'} · {record.reason || 'No reason recorded'}</p>)}
      </div>
    </div>
  </div>;
}
