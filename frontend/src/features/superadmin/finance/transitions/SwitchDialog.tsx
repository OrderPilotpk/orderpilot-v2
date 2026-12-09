import { useEffect, useRef, useState } from 'react';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { money } from '../subscriptions/subscriptionLogic';
import { formatDate } from '../subscriptions/subscriptionLogic';
import { blockerTitle, MODEL_LABEL, newIdempotencyKey, type ModelErrorInfo } from './transitionLogic';
import type { PlanVersionOption, PricingChoice, TargetModel } from './transitionTypes';

export interface SwitchSubmit { reason: string; idempotencyKey: string; planVersionId?: string; pricingChoice?: PricingChoice }

interface Props {
  open: boolean;
  /** `switch` runs now; `schedule` is monthly -> PAYG at the end of the paid period. */
  mode: 'switch' | 'schedule';
  to: TargetModel;
  boundary: string | null;
  planVersions: PlanVersionOption[];
  pending: boolean;
  error: ModelErrorInfo | null;
  blockedReason?: string | null;
  /** The blocked transition an immediate switch will cancel first (recovery fallback). */
  cancelsTransition?: boolean;
  onCancel: () => void;
  onSubmit: (value: SwitchSubmit) => void;
  onCloseAutoFocus?: (event: Event) => void;
}

/** The one dialog for an audited billing-model switch or schedule: reason, plan version (monthly) or pricing choice (PAYG), explicit effects, idempotent submit. */
export function SwitchDialog({ open, mode, to, boundary, planVersions, pending, error, blockedReason, cancelsTransition, onCancel, onSubmit, onCloseAutoFocus }: Props) {
  const [reason, setReason] = useState('');
  const [version, setVersion] = useState('');
  const [pricing, setPricing] = useState<PricingChoice>('payg_terms');
  const key = useRef(newIdempotencyKey());
  const locked = useRef(false);
  useEffect(() => {
    if (open) { setReason(''); setVersion(planVersions[0]?.id ?? ''); setPricing('payg_terms'); key.current = newIdempotencyKey(); locked.current = false; }
  }, [open, planVersions]);
  useEffect(() => { if (!pending) locked.current = false; }, [pending]);

  const trimmed = reason.trim();
  const needsVersion = to === 'monthly_subscription';
  const valid = trimmed.length >= 5 && (!needsVersion || version !== '');
  const canSubmit = valid && !pending && !blockedReason;
  const submit = () => {
    if (!canSubmit || locked.current) return;
    locked.current = true;                               // a double click sends one request, with one key
    onSubmit({ reason: trimmed, idempotencyKey: key.current, planVersionId: needsVersion ? version : undefined, pricingChoice: needsVersion ? undefined : pricing });
  };
  const title = mode === 'schedule' ? 'Schedule switch to pay as you go' : `Switch to ${MODEL_LABEL[to].toLowerCase()} now`;

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next && !pending) onCancel(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid="switch-dialog" onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>
            {mode === 'schedule'
              ? `The restaurant stays on its monthly plan until the paid period ends${boundary ? ` (${formatDate(boundary)})` : ''}. No renewal invoice is issued for that date.`
              : cancelsTransition ? 'This cancels the blocked change and switches immediately, in one step.' : 'The change takes effect immediately, after the server re-checks every condition.'}
          </DialogDescription>
        </DialogHeader>

        {needsVersion && (
          <label className="block text-sm font-medium text-ink">
            Plan version
            <select value={version} onChange={(e) => setVersion(e.target.value)} data-testid="plan-version-select" required
              className="mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm">
              {planVersions.length === 0 && <option value="">No published plan version</option>}
              {planVersions.map((p) => <option key={p.id} value={p.id}>{p.name} v{p.version} ({money(p.price_minor)} / month)</option>)}
            </select>
          </label>
        )}

        {!needsVersion && (
          <fieldset className="space-y-2 text-sm" data-testid="pricing-choice">
            <legend className="font-medium text-ink">Pricing on pay as you go</legend>
            <label className="flex items-start gap-2"><input type="radio" name="pricing" value="payg_terms" checked={pricing === 'payg_terms'} onChange={() => setPricing('payg_terms')} className="mt-1" /><span>Use the current pay-as-you-go terms</span></label>
            <label className="flex items-start gap-2"><input type="radio" name="pricing" value="keep_current" checked={pricing === 'keep_current'} onChange={() => setPricing('keep_current')} className="mt-1" /><span>Keep the restaurant&apos;s current percentage and fee limits</span></label>
          </fieldset>
        )}

        <div className="rounded-lg border border-line/60 bg-counter/50 p-3 text-sm text-ink-muted" data-testid="switch-effects">
          <p className="font-semibold text-ink">What this does and does not do</p>
          <ul className="mt-1 list-disc space-y-0.5 pl-5">
            <li>Past orders keep the billing model they were placed under, with their fees and payments.</li>
            <li>Wallet balances are never debited, credited or refunded by this change.</li>
            <li>{to === 'monthly_subscription' ? 'The free trial is never restarted and grace is never granted twice.' : 'The subscription is closed with no refund; paid periods stay on record.'}</li>
          </ul>
        </div>

        {blockedReason && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{blockedReason}</p>}
        <label className="block text-sm font-medium text-ink">
          Reason (required, recorded in the audit trail)
          <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} maxLength={500} required aria-required="true" data-testid="reason-input"
            className="mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm" />
        </label>

        {error && (
          <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" data-testid="dialog-error" data-code={error.code ?? ''}>
            <p className="font-semibold">{error.message}</p>
            {error.blockers.length > 0 && <ul className="mt-1 list-disc pl-5" data-testid="dialog-blockers">{error.blockers.map((b) => <li key={b.code}>{blockerTitle(b)}{b.count ? ` (${b.count})` : ''}</li>)}</ul>}
          </div>
        )}

        <DialogFooter className="gap-2">
          <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>Cancel</Button>
          <Button type="button" onClick={submit} disabled={!canSubmit} data-testid="switch-confirm">
            {pending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}{mode === 'schedule' ? 'Schedule' : 'Switch now'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
