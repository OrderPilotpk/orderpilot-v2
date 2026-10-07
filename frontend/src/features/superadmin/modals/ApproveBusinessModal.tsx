import { useEffect, useState } from 'react';
import { CheckCircle2, X } from 'lucide-react';

interface ApproveBusinessModalProps {
  isOpen: boolean;
  businessName: string;
  onClose: () => void;
  onApprove: (billingModel: 'pay_per_order') => Promise<void> | void;
}

export function ApproveBusinessModal({
  isOpen,
  businessName,
  onClose,
  onApprove,
}: ApproveBusinessModalProps) {
  const [billingModel, setBillingModel] = useState<'pay_per_order' | ''>('');
  const [isSubmitting, setIsSubmitting] = useState(false);

  useEffect(() => {
    if (isOpen) setBillingModel('');
  }, [isOpen]);

  if (!isOpen) return null;

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (billingModel !== 'pay_per_order' || isSubmitting) return;

    setIsSubmitting(true);
    try {
      await onApprove(billingModel);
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
            <p className="text-xs text-brand-muted mt-1">Select the canonical billing model before activation.</p>
          </div>
          <button type="button" aria-label="Close" onClick={onClose} className="p-1 text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="space-y-5 pt-5">
          <fieldset className="space-y-3">
            <legend className="text-xs font-bold text-brand-navy uppercase tracking-wide">Billing Model</legend>
            <label className="flex items-start gap-3 rounded-xl border border-brand-border p-3 cursor-pointer hover:bg-brand-bg/50">
              <input
                type="radio"
                name="approval-billing-model"
                value="pay_per_order"
                checked={billingModel === 'pay_per_order'}
                onChange={() => setBillingModel('pay_per_order')}
                className="mt-0.5"
              />
              <span>
                <span className="block text-sm font-semibold text-brand-navy">Pay Per Order</span>
                <span className="block text-xs text-brand-muted">Commercial fees accrue for eligible managed orders.</span>
              </span>
            </label>
            <label className="flex items-start gap-3 rounded-xl border border-brand-border p-3 opacity-60 cursor-not-allowed">
              <input type="radio" name="approval-billing-model" value="monthly_subscription" disabled className="mt-0.5" />
              <span>
                <span className="block text-sm font-semibold text-brand-navy">Monthly Subscription</span>
                <span className="block text-xs text-brand-muted">Coming soon — provisioning is not yet enabled.</span>
              </span>
            </label>
          </fieldset>

          <div className="flex justify-end gap-2.5 border-t border-brand-border/60 pt-4">
            <button type="button" onClick={onClose} className="px-4 py-2 text-xs font-semibold text-brand-muted bg-brand-bg rounded-xl border border-brand-border">
              Cancel
            </button>
            <button
              type="submit"
              disabled={billingModel !== 'pay_per_order' || isSubmitting}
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
