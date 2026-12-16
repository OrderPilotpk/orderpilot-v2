import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { onboardingApi, type ApprovalContext, type CommercialModelChoice } from '../../../api/onboarding.api';
import { formatPrice } from '../finance/plans/planLogic';

export interface ApprovalSubmission {
  commercial_model: CommercialModelChoice;
  plan_version_id?: string;
  reason?: string;
  reconsent_required?: boolean;
}

interface Props {
  business: { id: string; name: string } | null;
  pending?: boolean;
  error?: string | null;
  onCancel: () => void;
  onConfirm: (input: ApprovalSubmission) => void;
}

/** Shared by the Businesses list and Business 360: whether the approval dialog is needed (monthly onboarding control on). */
export function useMonthlyOnboardingEnabled(): boolean {
  const { data } = useQuery({ queryKey: ['onboarding-config'], queryFn: onboardingApi.getConfig, staleTime: 60_000, retry: false });
  return Boolean(data?.monthly_onboarding_enabled);
}

const MODEL_LABEL: Record<CommercialModelChoice, string> = { monthly_subscription: 'Monthly subscription', payg: 'Pay-as-you-go (PAYG)' };

/**
 * The SuperAdmin confirms the commercial model and the plan version before approving. Monthly is the default; PAYG stays an explicit
 * choice. Changing the plan the applicant accepted needs a reason and a decision on re-consent.
 */
export function ApproveBusinessDialog({ business, pending, error, onCancel, onConfirm }: Props) {
  const { data: context, isLoading, isError } = useQuery<ApprovalContext>({
    queryKey: ['approval-context', business?.id],
    queryFn: () => onboardingApi.getApprovalContext(business!.id),
    enabled: Boolean(business?.id),
    retry: false,
  });
  const [model, setModel] = useState<CommercialModelChoice>('monthly_subscription');
  const [versionId, setVersionId] = useState('');
  const [reason, setReason] = useState('');
  const [reconsent, setReconsent] = useState(true);
  // The applicant picked their plan at sign-up: approval simply confirms it. The list only opens when SuperAdmin chooses to change it (or when
  // there is nothing to confirm: no plan chosen, or the accepted version is gone).
  const [changing, setChanging] = useState(false);

  useEffect(() => {
    if (!context) return;
    setChanging(false);
    // The customer's own choice is the default; monthly otherwise.
    setModel(context.selected_model && context.models.includes(context.selected_model) ? context.selected_model : context.models.includes('monthly_subscription') ? 'monthly_subscription' : 'payg');
    setVersionId(context.requested?.still_available ? context.requested.plan_version_id : '');
    setReason('');
    setReconsent(true);
  }, [context]);

  const requested = context?.requested ?? null;
  // Pay-as-you-go for a customer who accepted a monthly plan is a change of model: it needs a reason and the customer's acceptance.
  const modelChanged = model === 'payg' && context?.selected_model === 'monthly_subscription';
  const planChanged = useMemo(() => model === 'monthly_subscription' && (!requested || versionId !== requested.plan_version_id), [model, requested, versionId]);
  const chosen = context?.plan_options.find((o) => o.plan_version_id === versionId) ?? null;
  const reasonOk = reason.trim().length >= 3;
  const canConfirm = Boolean(context) && !pending && (model === 'payg' ? !modelChanged || reasonOk : versionId !== '' && (!planChanged || reasonOk));

  const submit = () => {
    if (!canConfirm) return;
    onConfirm(model === 'payg'
      ? { commercial_model: 'payg', ...(modelChanged ? { reason: reason.trim(), reconsent_required: reconsent } : {}) }
      : { commercial_model: 'monthly_subscription', plan_version_id: versionId, ...(planChanged ? { reason: reason.trim(), reconsent_required: reconsent } : {}) });
  };

  return (
    <Dialog open={Boolean(business)} onOpenChange={(next) => { if (!next && !pending) onCancel(); }}>
      <DialogContent className="sm:max-w-lg" data-testid="approve-business-dialog">
        <DialogHeader>
          <DialogTitle>Approve {business?.name}</DialogTitle>
          <DialogDescription>Confirm how this restaurant is billed. A {context?.trial_days ?? 14}-day free trial starts when you approve.</DialogDescription>
        </DialogHeader>

        {isLoading && <p className="flex items-center gap-2 text-sm text-ink-muted" role="status"><Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />Loading the sign-up details…</p>}
        {isError && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">The sign-up details could not be loaded. Close this dialog and try again.</p>}

        {context?.fresh_consent?.required && (
          <p role="status" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-ink" data-testid="awaiting-customer-consent">
            Waiting for the customer to accept updated terms. This restaurant cannot be approved until they do. They see the terms when they sign in.
          </p>
        )}

        {context && (
          <form onSubmit={(e) => { e.preventDefault(); submit(); }} className="space-y-4">
            <fieldset className="space-y-2">
              <legend className="text-sm font-semibold text-ink">Commercial model</legend>
              {(['monthly_subscription', 'payg'] as CommercialModelChoice[]).filter((m) => context.models.includes(m)).map((m) => (
                <label key={m} className="flex cursor-pointer items-start gap-3 rounded-lg border border-line p-3 text-sm text-ink focus-within:ring-2 focus-within:ring-accent">
                  <input type="radio" name="commercial-model" value={m} checked={model === m} onChange={() => setModel(m)} className="mt-0.5 h-4 w-4 accent-accent" data-testid={`model-${m}`} />
                  <span>
                    <span className="block font-semibold">{MODEL_LABEL[m]}</span>
                    <span className="block text-ink-muted">{m === 'monthly_subscription' ? 'A fixed monthly plan. The default for new restaurants.' : 'Wallet-funded, a fee per order. Assign this only on purpose.'}</span>
                  </span>
                </label>
              ))}
            </fieldset>

            {model === 'monthly_subscription' && (
              <div className="space-y-3">
                {requested ? (
                  <p className="rounded-lg border border-line bg-counter p-3 text-sm text-ink" data-testid="requested-plan">
                    The applicant accepted <strong>{requested.name ?? requested.plan_slug}</strong>, version {requested.version}, at <strong>{formatPrice(requested.price_minor)}</strong> per month
                    {requested.still_available ? '.' : '. That version is no longer available, so choose a current plan.'}
                  </p>
                ) : (
                  <p className="rounded-lg border border-line bg-counter p-3 text-sm text-ink" data-testid="requested-plan">The applicant did not choose a plan. Choose one for them.</p>
                )}
                {requested?.still_available && !changing && (
                  <Button type="button" variant="outline" size="sm" onClick={() => setChanging(true)} data-testid="change-plan">Change the plan (needs a reason)</Button>
                )}
                {(!requested?.still_available || changing) && (
                <label className="block text-sm font-medium text-ink">
                  Plan and version
                  <select
                    value={versionId}
                    onChange={(e) => setVersionId(e.target.value)}
                    className="mt-1 h-11 w-full rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:h-10 sm:text-sm"
                    data-testid="plan-select"
                  >
                    <option value="">Choose a plan…</option>
                    {context.plan_options.map((o) => (
                      <option key={o.plan_version_id} value={o.plan_version_id}>
                        {o.name} v{o.version}, {formatPrice(o.price_minor)} per month{o.visibility === 'private' ? ' (private)' : ''}
                      </option>
                    ))}
                  </select>
                </label>
                )}
                {planChanged && versionId !== '' && (
                  <div className="space-y-2 rounded-lg border border-warning/30 bg-warning-soft p-3" data-testid="plan-changed-box">
                    <p className="text-sm text-ink">
                      {chosen ? `You are approving ${chosen.name} v${chosen.version} at ${formatPrice(chosen.price_minor)} per month` : 'You are approving a different plan'}, not the one the applicant accepted. Approval stays blocked until the customer accepts the new terms.
                    </p>
                    <label className="block text-sm font-medium text-ink">
                      Reason (required, recorded in the audit trail)
                      <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={2} data-testid="approve-reason" aria-required="true"
                        className="mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm" />
                    </label>
                    <label className="flex items-start gap-2 text-sm text-ink">
                      <input type="checkbox" checked={reconsent} onChange={(e) => setReconsent(e.target.checked)} className="mt-0.5 h-4 w-4 accent-accent" data-testid="approve-reconsent" />
                      <span>The owner must accept this plan and price again before paying.</span>
                    </label>
                  </div>
                )}
              </div>
            )}

            {modelChanged && (
              <div className="space-y-2 rounded-lg border border-warning/30 bg-warning-soft p-3" data-testid="model-changed-box">
                <p className="text-sm text-ink">The applicant accepted a monthly plan, not pay-as-you-go. Approval stays blocked until the customer accepts pay-as-you-go.</p>
                <label className="block text-sm font-medium text-ink">
                  Reason (required, recorded in the audit trail)
                  <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={2} data-testid="approve-reason" aria-required="true"
                    className="mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm" />
                </label>
              </div>
            )}

            {error && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" data-testid="approve-error">{error}</p>}

            <DialogFooter>
              <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>Cancel</Button>
              <Button type="submit" disabled={!canConfirm} data-testid="approve-confirm">
                {pending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                {pending ? 'Approving…' : 'Approve and start the trial'}
              </Button>
            </DialogFooter>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}
