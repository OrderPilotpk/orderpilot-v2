import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { useServicingDisabled } from './servicingStore';
import type { SubscriptionErrorInfo } from './subscriptionLogic';
import { ActionError, SERVICING_OFF_HINT } from './SubscriptionUi';

export const fieldCls = 'mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm';

interface Props {
  open: boolean;
  title: string;
  description: string;
  confirmLabel: string;
  destructive?: boolean;
  /** Extra form validity from the fields in `children` (the reason is validated here). */
  valid?: boolean;
  /** Text of a checkbox the administrator must tick before the action can run (destructive or money-affecting actions). */
  confirmation?: string;
  pending: boolean;
  error: SubscriptionErrorInfo | null;
  children?: ReactNode;
  onCancel: () => void;
  onConfirm: (reason: string) => void;
  onCloseAutoFocus?: (event: Event) => void;
  testId: string;
}

/**
 * One dialog for every audited subscription control: an explanation and fields (children), a required reason, an optional explicit
 * confirmation checkbox, a polite live error (role=alert), a double-submit lock and the servicing gate. Escape and Cancel close it; focus is
 * returned to the opener by the caller through `onCloseAutoFocus`.
 */
export function ControlDialog({ open, title, description, confirmLabel, destructive, valid = true, confirmation, pending, error, children, onCancel, onConfirm, onCloseAutoFocus, testId }: Props) {
  const [reason, setReason] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const locked = useRef(false);
  const servicingOff = useServicingDisabled();
  useEffect(() => { if (open) { setReason(''); setConfirmed(false); locked.current = false; } }, [open]);
  useEffect(() => { if (!pending) locked.current = false; }, [pending]);
  const canSubmit = reason.trim().length >= 3 && valid && (!confirmation || confirmed) && !pending && !servicingOff;
  const submit = () => {
    if (!canSubmit || locked.current) return;
    locked.current = true;
    onConfirm(reason.trim());
  };
  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next && !pending) onCancel(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid={testId} onCloseAutoFocus={onCloseAutoFocus}>
        <form onSubmit={(e) => { e.preventDefault(); submit(); }} className="space-y-4" aria-label={title}>
          <DialogHeader>
            <DialogTitle>{title}</DialogTitle>
            <DialogDescription>{description}</DialogDescription>
          </DialogHeader>
          {children}
          <label className="block text-sm font-medium text-ink">
            Reason (required, recorded in the audit trail)
            <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} maxLength={500} required aria-required="true" data-testid="reason-input" className={fieldCls} />
          </label>
          {confirmation && (
            <label className="flex items-start gap-2 text-sm text-ink">
              <input type="checkbox" className="mt-1" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} data-testid="control-confirm" />
              <span>{confirmation}</span>
            </label>
          )}
          {servicingOff && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{SERVICING_OFF_HINT}</p>}
          <ActionError error={error} testId="dialog-error" />
          <DialogFooter className="gap-2">
            <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>Cancel</Button>
            <Button type="submit" variant={destructive ? 'destructive' : 'default'} disabled={!canSubmit} data-testid="reason-confirm">
              {pending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}{confirmLabel}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
