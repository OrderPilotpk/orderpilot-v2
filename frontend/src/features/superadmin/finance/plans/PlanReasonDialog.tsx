import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import type { PlanErrorInfo } from './planLogic';

interface Props {
  open: boolean;
  title: string;
  description: string;
  confirmLabel: string;
  destructive?: boolean;
  /** When false the dialog only asks for confirmation (no reason field), e.g. delete, which takes no reason in the contract. */
  requireReason?: boolean;
  /** Optional length rules for the reason (trimmed). */
  minLength?: number;
  maxLength?: number;
  blockedReason?: string | null;
  error?: PlanErrorInfo | null;
  pending?: boolean;
  children?: ReactNode;
  onCancel: () => void;
  onConfirm: (reason: string) => void;
  /** Where focus goes when the dialog closes (dialogs opened by state have no Trigger for Radix to return to). */
  onCloseAutoFocus?: (event: Event) => void;
  testId?: string;
}

/** One confirmation dialog for every audited plan action (publish, archive, restore, presentation edit): a written reason is required. */
export function PlanReasonDialog({ open, title, description, confirmLabel, destructive, requireReason = true, minLength = 1, maxLength, blockedReason, error, pending, children, onCancel, onConfirm, onCloseAutoFocus, testId }: Props) {
  const [reason, setReason] = useState('');
  const locked = useRef(false);
  useEffect(() => { if (open) { setReason(''); locked.current = false; } }, [open]);
  useEffect(() => { if (!pending) locked.current = false; }, [pending]);
  const trimmed = reason.trim();
  const canSubmit = (!requireReason || trimmed.length >= minLength) && !blockedReason && !pending;
  const submit = () => {
    if (!canSubmit || locked.current) return;
    locked.current = true;
    onConfirm(trimmed);
  };
  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next && !pending) onCancel(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid={testId} onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>
        {children}
        {blockedReason && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{blockedReason}</p>}
        {requireReason && (
          <label className="block text-sm font-medium text-ink">
            Reason (required, recorded in the audit trail)
            <textarea
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              rows={3}
              maxLength={maxLength}
              required
              aria-required="true"
              data-testid="reason-input"
              className="mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm"
            />
          </label>
        )}
        {error && (
          <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" data-testid="dialog-error">
            <p className="font-semibold">{error.message}</p>
            {error.items.length > 0 && <ul className="mt-1 list-disc pl-5">{error.items.map((item) => <li key={item}>{item}</li>)}</ul>}
          </div>
        )}
        <DialogFooter className="gap-2">
          <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>Cancel</Button>
          <Button type="button" variant={destructive ? 'destructive' : 'default'} onClick={submit} disabled={!canSubmit} data-testid="reason-confirm">
            {pending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}{confirmLabel}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
