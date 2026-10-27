import { useEffect, useState } from 'react';
import { AlertTriangle, CheckCircle2, ShieldCheck, X } from 'lucide-react';
import { formatPkrMinor } from '../api/subscriptionBillingAdminApi';

export interface ApproveBusinessModalProps {
  isOpen: boolean;
  businessName: string;
  requestedBillingModel?: 'pay_per_order' | 'monthly_subscription';
  requestedPlanName?: string | null;
  requestedPlanVersion?: number | null;
  requestedPlanPriceMinor?: number | null;
  requestedPlanCurrency?: string | null;
  requestedPlanVersionId?: string | null;
  isRequestedVersionEligible?: boolean | null;
  onClose: () => void;
  onApprove: (
    payload:
      | 'pay_per_order'
      | { billing_model: 'monthly_subscription'; plan_version_id?: string }
      | { billing_model: 'pay_per_order'; trial_days?: number }
      | any
  ) => Promise<void> | void;
}

export function ApproveBusinessModal({
  isOpen,
  businessName,
  requestedBillingModel = 'pay_per_order',
  requestedPlanName,
  requestedPlanVersion,
  requestedPlanPriceMinor,
  requestedPlanCurrency: _currency,
  requestedPlanVersionId,
  isRequestedVersionEligible,
  onClose,
  onApprove,
}: ApproveBusinessModalProps) {
  const isMonthly = requestedBillingModel === 'monthly_subscription';
  const [billingModel, setBillingModel] = useState<'pay_per_order' | 'monthly_subscription' | ''>(() =>
    isMonthly ? 'monthly_subscription' : ''
  );
  const [isSubmitting, setIsSubmitting] = useState(false);

  useEffect(() => {
    if (isOpen) {
      setBillingModel(isMonthly ? 'monthly_subscription' : '');
    }
  }, [isOpen, isMonthly]);

  if (!isOpen) return null;

  const isStaleMonthly = isMonthly && isRequestedVersionEligible === false;
  const canApprove =
    !isSubmitting &&
    billingModel !== '' &&
    (!isMonthly || (billingModel === 'monthly_subscription' && !isStaleMonthly));

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!canApprove) return;

    setIsSubmitting(true);
    try {
      if (billingModel === 'monthly_subscription') {
        await onApprove({
          billing_model: 'monthly_subscription',
          plan_version_id: requestedPlanVersionId || undefined,
        });
      } else {
        await onApprove('pay_per_order');
      }
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs">
      <div className="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-brand-border">
        <div className="flex items-start justify-between gap-4 border-b border-brand-border/60 pb-4">
          <div>
            <h2 className="text-lg font-bold text-brand-navy">Approve {businessName}</h2>
            <p className="text-xs text-brand-muted mt-1">
              {isMonthly
                ? 'Review requested Monthly subscription tier before activation.'
                : 'Select the canonical billing model before activation.'}
            </p>
          </div>
          <button type="button" aria-label="Close" onClick={onClose} className="p-1 text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="space-y-5 pt-5">
          <fieldset className="space-y-3">
            <legend className="text-xs font-bold text-brand-navy uppercase tracking-wide">Billing Model</legend>

            {/* Pay Per Order Option */}
            <label
              className={`flex items-start gap-3 rounded-xl border border-brand-border p-3 ${
                isMonthly ? 'opacity-60 cursor-not-allowed bg-slate-50' : 'cursor-pointer hover:bg-brand-bg/50'
              }`}
            >
              <input
                type="radio"
                name="approval-billing-model"
                value="pay_per_order"
                checked={billingModel === 'pay_per_order'}
                disabled={isMonthly}
                onChange={() => !isMonthly && setBillingModel('pay_per_order')}
                className="mt-0.5"
              />
              <span>
                <span className="block text-sm font-semibold text-brand-navy">Pay Per Order</span>
                <span className="block text-xs text-brand-muted">
                  {isMonthly
                    ? 'Applicant selected Monthly Subscription — switching models during approval is not permitted.'
                    : 'Commercial fees accrue for eligible managed orders.'}
                </span>
              </span>
            </label>

            {/* Monthly Subscription Option */}
            <label
              className={`flex items-start gap-3 rounded-xl border border-brand-border p-3 ${
                !isMonthly ? 'opacity-60 cursor-not-allowed bg-slate-50' : 'cursor-pointer hover:bg-brand-bg/50'
              }`}
            >
              <input
                type="radio"
                name="approval-billing-model"
                value="monthly_subscription"
                checked={billingModel === 'monthly_subscription'}
                disabled={!isMonthly}
                onChange={() => isMonthly && setBillingModel('monthly_subscription')}
                className="mt-0.5"
              />
              <span>
                <span className="block text-sm font-semibold text-brand-navy">Monthly Subscription</span>
                <span className="block text-xs text-brand-muted">
                  {!isMonthly
                    ? 'Coming soon — provisioning is not yet enabled.'
                    : 'Prepaid fixed monthly subscription tier.'}
                </span>
              </span>
            </label>
          </fieldset>

          {/* Monthly Details Card */}
          {isMonthly && (
            <div className="space-y-3">
              <div className="p-3.5 rounded-xl bg-purple-50/70 border border-purple-200/80 space-y-2 text-xs">
                <div className="flex items-center justify-between">
                  <span className="font-bold text-purple-900">Requested Monthly Plan:</span>
                  <span className="px-2 py-0.5 rounded-md bg-purple-200 text-purple-800 font-bold text-[11px]">
                    v{requestedPlanVersion ?? 1}
                  </span>
                </div>
                <div className="flex items-baseline justify-between">
                  <span className="text-purple-800 font-medium">
                    {requestedPlanName || 'Monthly Subscription'}
                  </span>
                  <span className="text-sm font-extrabold text-purple-950">
                    {formatPkrMinor(requestedPlanPriceMinor)} / month
                  </span>
                </div>
                <div className="pt-1 border-t border-purple-200/60 flex items-center gap-1.5 text-emerald-700 font-semibold text-[11px]">
                  <ShieldCheck className="w-4 h-4 text-emerald-600 shrink-0" />
                  <span>14-day trial starts on approval.</span>
                </div>
              </div>

              {/* Stale Plan Warning */}
              {isStaleMonthly && (
                <div className="p-3 rounded-xl bg-amber-50 border border-amber-300 flex items-start gap-2.5 text-xs text-amber-900">
                  <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                  <div className="space-y-1">
                    <span className="font-bold block">Plan Version Ineligible</span>
                    <span className="text-amber-800 block text-[11px] leading-relaxed">
                      The requested plan version is unpublished, archived, superseded or no longer active.
                      Approval is disabled. The business must remain pending until resolved.
                    </span>
                  </div>
                </div>
              )}
            </div>
          )}

          <div className="flex justify-end gap-2.5 border-t border-brand-border/60 pt-4">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 text-xs font-semibold text-brand-muted bg-brand-bg rounded-xl border border-brand-border"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={!canApprove}
              className="inline-flex items-center gap-2 px-4 py-2 text-xs font-semibold text-white bg-brand-primary rounded-xl disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <CheckCircle2 className="w-4 h-4" />
              {isSubmitting ? 'Approving…' : 'Approve & Activate'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
