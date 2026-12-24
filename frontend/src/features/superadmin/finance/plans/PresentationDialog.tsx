import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Input } from '../../../../components/ui/input';
import { PlanReasonDialog } from './PlanReasonDialog';
import { usePlanMutations } from './planApi';
import { mapPlanError, type PlanErrorInfo } from './planLogic';
import type { Plan, PlanVisibility } from './planTypes';

/** Presentation-only edits (`PATCH /subscription-plans/{plan}`): internal name, visibility, display order, recommended. A reason is required. */
export function PresentationDialog({ plan, onClose, onCloseAutoFocus }: { plan: Plan | null; onClose: () => void; onCloseAutoFocus?: (event: Event) => void }) {
  const { present } = usePlanMutations();
  const [internalName, setInternalName] = useState('');
  const [visibility, setVisibility] = useState<PlanVisibility>('public');
  const [order, setOrder] = useState('1');
  const [recommended, setRecommended] = useState(false);
  const [error, setError] = useState<PlanErrorInfo | null>(null);

  useEffect(() => {
    if (!plan) return;
    setInternalName(plan.internal_name); setVisibility(plan.visibility); setOrder(String(plan.display_order)); setRecommended(plan.is_recommended); setError(null);
  }, [plan]);

  const orderValid = /^\d+$/.test(order);
  const nameValid = internalName.trim().length > 0;
  const changed = !!plan && (internalName.trim() !== plan.internal_name || visibility !== plan.visibility || Number(order) !== plan.display_order || recommended !== plan.is_recommended);
  const blocked = !nameValid ? 'Enter an internal name.' : !orderValid ? 'Display order must be a whole number.' : !changed ? 'Change something first.' : null;

  const confirm = async (reason: string) => {
    if (!plan) return;
    setError(null);
    try {
      await present.mutateAsync({ id: plan.id, internal_name: internalName.trim(), visibility, display_order: Number(order), is_recommended: recommended, reason });
      toast.success('Presentation updated.');
      onClose();
    } catch (e) { setError(mapPlanError(e)); }
  };

  return (
    <PlanReasonDialog
      open={!!plan}
      testId="presentation-dialog"
      onCloseAutoFocus={onCloseAutoFocus}
      title={`Presentation: ${plan?.internal_name ?? ''}`}
      description="Visibility, display order and the recommended flag. Recommending this plan clears the flag on every other plan."
      confirmLabel="Save presentation"
      blockedReason={blocked}
      pending={present.isPending}
      error={error}
      onCancel={onClose}
      onConfirm={(reason) => void confirm(reason)}
    >
      <div className="space-y-3">
        <label className="block text-sm font-medium text-ink">Internal name
          <Input value={internalName} onChange={(e) => setInternalName(e.target.value)} className="mt-1" />
        </label>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="block text-sm font-medium text-ink">Visibility
            <select value={visibility} onChange={(e) => setVisibility(e.target.value as PlanVisibility)} className="mt-1 h-11 w-full rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:h-10 sm:text-sm">
              <option value="public">Public</option>
              <option value="private">Private</option>
            </select>
          </label>
          <label className="block text-sm font-medium text-ink">Display order
            <Input inputMode="numeric" value={order} onChange={(e) => setOrder(e.target.value)} className="mt-1" />
          </label>
        </div>
        <label className="flex min-h-11 items-center gap-2 text-sm font-medium text-ink">
          <input type="checkbox" checked={recommended} onChange={(e) => setRecommended(e.target.checked)} className="h-5 w-5 rounded border-line-strong accent-emerald-600 focus-visible:ring-2 focus-visible:ring-accent" />
          Show as recommended
        </label>
      </div>
    </PlanReasonDialog>
  );
}
