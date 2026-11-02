import { useState } from 'react';
import { AlertCircle, CalendarClock, Loader2, X } from 'lucide-react';
import { subscriptionBillingAdminApi, TrialExtensionPreview } from '../api/subscriptionBillingAdminApi';

interface Props {
  businessId: string;
  businessName: string;
  onClose: () => void;
  onComplete: () => Promise<void> | void;
}

const localDate = (value: string | null, timezone: string) => value
  ? new Intl.DateTimeFormat('en', { dateStyle: 'medium', timeZone: timezone }).format(new Date(value))
  : '—';

const currency = (minor: number, code: string) => `${code} ${(minor / 100).toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const newIdempotencyKey = () => crypto.randomUUID();

export function TrialExtensionDialog({ businessId, businessName, onClose, onComplete }: Props) {
  const [date, setDate] = useState('');
  const [reason, setReason] = useState('');
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  const [preview, setPreview] = useState<TrialExtensionPreview | null>(null);
  const [isPreviewing, setIsPreviewing] = useState(false);
  const [isConfirming, setIsConfirming] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  const requestPreview = async () => {
    if (!date) return;
    setIsPreviewing(true);
    setError(null);
    setSuccess(null);
    try {
      setPreview(await subscriptionBillingAdminApi.previewTrialExtension(businessId, date));
    } catch (err) {
      setPreview(null);
      setError(err instanceof Error ? err.message : 'Could not load the server preview. Try again.');
    } finally {
      setIsPreviewing(false);
    }
  };

  const confirm = async () => {
    if (!preview?.financially_safe || !preview.state_version || !date || !reason.trim()) return;
    setIsConfirming(true);
    setError(null);
    setSuccess(null);
    try {
      const result = await subscriptionBillingAdminApi.confirmTrialExtension(businessId, {
        new_trial_ends_on: date,
        reason: reason.trim(),
        idempotency_key: idempotencyKey,
        state_version: preview.state_version,
      });
      setSuccess(`Trial expiry updated to ${localDate(result.trial_ends_at, preview.business_timezone)}.`);
      await onComplete();
    } catch (err) {
      const message = err instanceof Error ? err.message : 'The trial could not be extended.';
      setError(message);
      if (message.includes('STALE_PREVIEW')) setPreview(null);
    } finally {
      setIsConfirming(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !isConfirming) onClose(); }}>
      <section role="dialog" aria-modal="true" aria-labelledby="trial-extension-title" className="w-full max-w-xl rounded-2xl border border-brand-border bg-white p-5 shadow-2xl space-y-4">
        <header className="flex items-start justify-between gap-3">
          <div className="flex items-start gap-3">
            <span className="rounded-xl bg-indigo-50 p-2 text-indigo-700"><CalendarClock className="h-5 w-5" /></span>
            <div>
              <h2 id="trial-extension-title" className="text-base font-bold text-brand-navy">Extend Monthly trial</h2>
              <p className="mt-1 text-xs text-brand-muted">{businessName} · Server checks billing and access before confirmation.</p>
            </div>
          </div>
          <button type="button" onClick={onClose} disabled={isConfirming} aria-label="Close" className="rounded-lg p-1 text-brand-muted hover:bg-slate-100"><X className="h-5 w-5" /></button>
        </header>

        <div className="grid gap-3 sm:grid-cols-2">
          <label className="text-xs font-semibold text-brand-navy">New trial expiry
            <input type="date" value={date} onChange={(event) => { setDate(event.target.value); setIdempotencyKey(newIdempotencyKey()); setPreview(null); setError(null); setSuccess(null); }} className="mt-1.5 w-full rounded-lg border border-brand-border px-3 py-2 text-sm" />
          </label>
          <label className="text-xs font-semibold text-brand-navy">Reason (required)
            <input value={reason} onChange={(event) => { setReason(event.target.value); setIdempotencyKey(newIdempotencyKey()); }} maxLength={500} placeholder="Why is this extension needed?" className="mt-1.5 w-full rounded-lg border border-brand-border px-3 py-2 text-sm" />
          </label>
        </div>

        <button type="button" onClick={requestPreview} disabled={!date || isPreviewing || isConfirming} className="inline-flex items-center gap-2 rounded-lg border border-brand-border px-3 py-2 text-xs font-semibold text-brand-navy disabled:opacity-50">
          {isPreviewing && <Loader2 className="h-4 w-4 animate-spin" />}{isPreviewing ? 'Checking billing and access…' : 'Preview extension'}
        </button>

        {preview && <div className="rounded-xl border border-brand-border bg-slate-50 p-4 text-xs space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <div><span className="text-brand-muted">Current trial expiry</span><p className="mt-1 font-semibold text-brand-navy">{localDate(preview.current_trial_ends_at, preview.business_timezone)}</p></div>
            <div><span className="text-brand-muted">Proposed expiry · {preview.business_timezone}</span><p className="mt-1 font-semibold text-brand-navy">{localDate(preview.proposed_trial_ends_at, preview.business_timezone)}</p></div>
            <div><span className="text-brand-muted">Billing status</span><p className="mt-1 font-semibold text-brand-navy">{preview.billing_status.label}</p></div>
            <div><span className="text-brand-muted">Operational access</span><p className="mt-1 font-semibold text-brand-navy">{preview.access_status.allowed ? 'Available' : `Restricted${preview.access_status.reason ? ` · ${preview.access_status.reason}` : ''}`}</p></div>
            <div><span className="text-brand-muted">Due now</span><p className="mt-1 font-semibold text-brand-navy">{currency(preview.amount_due_now_minor, preview.currency)}</p></div>
            <div><span className="text-brand-muted">Upcoming amount</span><p className="mt-1 font-semibold text-brand-navy">{currency(preview.upcoming_amount_minor, preview.currency)}</p></div>
          </div>
          <div className="border-t border-brand-border pt-3">
            <span className="font-semibold text-brand-navy">Invoice, payment and access impact</span>
            <p className="mt-1 text-brand-muted">{preview.invoice_impact.impact}</p>
            <p className="mt-1 text-brand-muted">{preview.access_impact.explanation} Trial eligibility would run through {localDate(preview.access_impact.trial_eligible_through, preview.business_timezone)}.</p>
            {preview.invoice_impact.current_invoice && <p className="mt-1 text-brand-muted">Current invoice {preview.invoice_impact.current_invoice.invoice_number}: {currency(preview.invoice_impact.current_invoice.amount_minor, preview.invoice_impact.current_invoice.currency)}, due {localDate(preview.invoice_impact.current_invoice.due_at, preview.business_timezone)}. {preview.financially_safe ? 'If confirmed, its finalized snapshot stays unchanged and its open balance is superseded by the replacement.' : 'The invoice and its collectible balance remain unchanged while blocked.'}</p>}
            {preview.invoice_impact.replacement_invoice && <div className="mt-2 rounded-lg border border-indigo-100 bg-white p-3">
              <p className="font-semibold text-brand-navy">Proposed replacement: {currency(preview.invoice_impact.replacement_invoice.amount_minor, preview.invoice_impact.replacement_invoice.currency)}</p>
              <p className="mt-1 text-brand-muted">Due {localDate(preview.invoice_impact.replacement_invoice.due_at, preview.business_timezone)} · service period {localDate(preview.invoice_impact.replacement_invoice.period_start, preview.business_timezone)} – {localDate(preview.invoice_impact.replacement_invoice.period_end, preview.business_timezone)}</p>
              <p className="mt-1 text-brand-muted">{preview.invoice_impact.replacement_invoice.policy_explanation}</p>
              {preview.invoice_impact.replacement_invoice.proration.policy === 'anchored_cycle_seconds_half_up' && <p className="mt-1 text-brand-muted">Prorated {String(preview.invoice_impact.replacement_invoice.proration.entitled_seconds)} of {String(preview.invoice_impact.replacement_invoice.proration.full_cycle_seconds)} seconds in the anchored cycle.</p>}
              <p className="mt-2 text-brand-muted">The paid service period starts after the extended trial; current operational access remains governed by billing and security controls.</p>
            </div>}
            {preview.invoice_impact.conflicting_invoice && <p className="mt-1 font-semibold text-rose-700">Conflicting invoice {preview.invoice_impact.conflicting_invoice.invoice_number} is due {localDate(preview.invoice_impact.conflicting_invoice.due_at, preview.business_timezone)}.</p>}
            {preview.invoice_impact.overlaps_existing_paid_coverage && <p className="mt-1 font-semibold text-rose-700">The requested dates overlap an already paid service period.</p>}
          </div>
          {preview.blocking_reason && <p role="alert" className="flex gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900"><AlertCircle className="h-4 w-4 shrink-0" />{preview.blocking_reason}</p>}
          {preview.financially_safe && <p className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-emerald-800">Server checks passed. No existing invoice or payment record will be changed.</p>}
        </div>}

        {error && <p role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800">{error}{error.includes('STALE_PREVIEW') && ' Preview again to see the current state.'}</p>}
        {success && <p role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800">{success}</p>}
        <footer className="flex justify-end gap-2 border-t border-brand-border pt-3">
          <button type="button" onClick={onClose} className="rounded-lg px-3 py-2 text-xs font-semibold text-brand-muted hover:bg-slate-100">Close</button>
          <button type="button" onClick={confirm} disabled={!preview?.financially_safe || !reason.trim() || isConfirming || isPreviewing || Boolean(success)} className="inline-flex items-center gap-2 rounded-lg bg-brand-primary px-4 py-2 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">
            {isConfirming && <Loader2 className="h-4 w-4 animate-spin" />}{isConfirming ? 'Confirming…' : 'Confirm extension'}
          </button>
        </footer>
      </section>
    </div>
  );
}
