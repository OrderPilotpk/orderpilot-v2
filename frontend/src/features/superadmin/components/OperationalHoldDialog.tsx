import { useEffect, useState } from 'react';
import { subscriptionBillingAdminApi, type OperationalHoldPreview } from '../api/subscriptionBillingAdminApi';

type Props = { businessId: string; businessName: string; hold: boolean; onClose: () => void; onComplete: () => void };
const readable = (codes?: string[]) => (codes || []).map(code => code.replace(/_/g, ' ').toLowerCase()).join(', ');

export function OperationalHoldDialog({ businessId, businessName, hold, onClose, onComplete }: Props) {
  const [preview, setPreview] = useState<OperationalHoldPreview | null>(null);
  const [reason, setReason] = useState('');
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [requestKey, setRequestKey] = useState(() => crypto.randomUUID());

  const refresh = async () => {
    setLoading(true);
    setPreview(null);
    setError(null);
    try {
      setPreview(await subscriptionBillingAdminApi.previewOperationalHold(businessId, hold));
      setRequestKey(crypto.randomUUID());
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Preview unavailable. Try again.');
    } finally {
      setLoading(false);
    }
  };
  useEffect(() => { void refresh(); }, [businessId, hold]);
  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => { if (event.key === 'Escape' && !submitting) onClose(); };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [onClose, submitting]);

  const confirm = async () => {
    if (!preview?.can_confirm || !reason.trim()) return;
    setSubmitting(true);
    setError(null);
    try {
      await subscriptionBillingAdminApi.confirmOperationalHold(businessId, {
        hold, reason: reason.trim(), idempotency_key: requestKey, state_version: preview.state_version,
      });
      onComplete();
    } catch (err) {
      const message = err instanceof Error ? err.message : 'The action could not be confirmed.';
      if (message.includes('STALE_PREVIEW')) setPreview(null);
      setError(message);
    } finally {
      setSubmitting(false);
    }
  };

  return <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4">
    <div role="dialog" aria-modal="true" aria-labelledby="operational-hold-title" className="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl space-y-4">
      <div><h2 id="operational-hold-title" className="text-lg font-bold text-brand-navy">{hold ? 'Pause' : 'Resume'} operations</h2><p className="text-sm text-brand-muted">{businessName} · Financial operational hold</p></div>
      <p className="text-sm text-brand-slate">{hold ? 'New managed orders and AI automation will be held. Existing invoices, payments and the billing contract stay intact.' : 'Only this operational hold will be cleared. Unpaid Monthly coverage and security suspension still restrict access.'}</p>
      {loading ? <p role="status" className="text-sm text-brand-muted">Checking current access…</p> : preview && <div className="rounded-xl border border-brand-border bg-brand-bg/40 p-3 text-sm space-y-1">
        <p>Operational hold — now: <strong>{preview.currently_held ? 'Active' : 'Not active'}</strong>; after confirmation: <strong>{preview.proposed_held ? 'Active' : 'Cleared'}</strong></p>
        <p>New managed orders — now: <strong>{preview.current_access.allowed ? 'Allowed' : `Restricted · ${preview.current_access.reason_code || 'Reason unavailable'}`}</strong>; after: <strong>{preview.proposed_access.allowed ? 'Allowed' : `Restricted · ${preview.proposed_access.reason_code || 'Reason unavailable'}`}</strong></p>
        <p>AI automation — now: <strong>{preview.current_ai_access.allowed ? 'Allowed' : 'Restricted'}</strong>; after: <strong>{preview.proposed_ai_access.allowed ? 'Allowed' : 'Restricted'}</strong></p>
        {(preview.proposed_access.restriction_codes?.length || preview.proposed_ai_access.restriction_codes?.length) ? <p className="text-xs text-amber-900">Other access restrictions remain: {readable(Array.from(new Set([...(preview.proposed_access.restriction_codes || []), ...(preview.proposed_ai_access.restriction_codes || [])])))}</p> : null}
        <p className="text-xs text-brand-muted">Previewed {new Date(preview.previewed_at).toLocaleString()} · {preview.effective_rule}</p>
        {preview.security_suspended && <p className="text-rose-700">Security suspension remains in place.</p>}
        {!preview.can_confirm && <p className="text-amber-800">{preview.blocking_reason}</p>}
      </div>}
      <label className="block text-sm font-semibold text-brand-navy">Reason <span className="text-rose-700">*</span><textarea autoFocus value={reason} onChange={event => setReason(event.target.value)} maxLength={500} rows={3} className="mt-1 w-full rounded-lg border border-brand-border p-2 text-sm font-normal" /></label>
      {error && <p role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-2 text-sm text-rose-700">{error}</p>}
      <div className="flex flex-wrap justify-end gap-2"><button type="button" className="rounded-lg border border-brand-border px-3 py-2 text-sm" onClick={onClose} disabled={submitting}>Cancel</button><button type="button" className="rounded-lg border border-brand-primary px-3 py-2 text-sm font-semibold text-brand-primary" onClick={() => void refresh()} disabled={loading || submitting}>Refresh preview</button><button type="button" className="rounded-lg bg-brand-primary px-3 py-2 text-sm font-semibold text-white disabled:opacity-50" onClick={() => void confirm()} disabled={loading || submitting || !preview?.can_confirm || !reason.trim()}>{submitting ? 'Confirming…' : `Confirm ${hold ? 'pause' : 'resume'}`}</button></div>
    </div>
  </div>;
}
