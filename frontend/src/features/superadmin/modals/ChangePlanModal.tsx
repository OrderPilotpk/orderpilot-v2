import { useState } from 'react';
import { CreditCard, X, Check } from 'lucide-react';
import { Business, PlanType, MOCK_PLANS } from '../mock/mockAdminData';

interface ChangePlanModalProps {
  business: Business | null;
  isOpen: boolean;
  onClose: () => void;
  onConfirm: (businessId: string, newPlan: PlanType) => void;
}

export function ChangePlanModal({ business, isOpen, onClose, onConfirm }: ChangePlanModalProps) {
  const [selectedPlan, setSelectedPlan] = useState<PlanType>(business?.plan || 'Pro');

  if (!isOpen || !business) return null;

  const handleAction = () => {
    onConfirm(business.id, selectedPlan);
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-brand-border space-y-5">
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-purple-100 text-purple-700">
              <CreditCard className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-brand-navy">Change Subscription Plan</h2>
              <p className="text-xs text-brand-muted">{business.name} (Current: {business.plan})</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="space-y-3">
          {MOCK_PLANS.map((p) => {
            const isSelected = selectedPlan === p.name;
            return (
              <div
                key={p.id}
                onClick={() => setSelectedPlan(p.name)}
                className={`p-3.5 rounded-xl border cursor-pointer transition-all flex items-center justify-between ${
                  isSelected
                    ? 'border-brand-primary bg-brand-primary-light/30 ring-1 ring-brand-primary'
                    : 'border-brand-border hover:border-brand-border-dark bg-white'
                }`}
              >
                <div>
                  <div className="flex items-center gap-2">
                    <span className="font-bold text-sm text-brand-navy">{p.name} Plan</span>
                    {business.plan === p.name && (
                      <span className="text-[10px] font-bold px-2 py-0.2 rounded bg-slate-200 text-slate-700">
                        Current
                      </span>
                    )}
                  </div>
                  <p className="text-xs text-brand-muted mt-0.5">{p.description}</p>
                </div>
                <div className="text-right shrink-0 ml-3">
                  <div className="font-bold text-sm text-brand-navy">
                    Rs. {p.priceMonthly.toLocaleString()} <span className="text-[11px] font-normal text-brand-muted">/mo</span>
                  </div>
                  <div className="text-[11px] text-brand-muted">Up to {p.maxStaffUsers} staff</div>
                </div>
              </div>
            );
          })}
        </div>

        <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-brand-border/60">
          <button
            onClick={onClose}
            className="px-4 py-2 text-xs font-semibold text-brand-muted hover:text-brand-navy bg-brand-bg rounded-xl border border-brand-border"
          >
            Cancel
          </button>
          <button
            onClick={handleAction}
            className="px-4 py-2 text-xs font-semibold text-white bg-brand-primary hover:bg-brand-primary-hover rounded-xl shadow-xs flex items-center gap-1.5"
          >
            <Check className="w-4 h-4" />
            Apply Plan Change
          </button>
        </div>
      </div>
    </div>
  );
}
