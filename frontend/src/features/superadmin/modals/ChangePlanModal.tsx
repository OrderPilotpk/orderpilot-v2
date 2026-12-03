import { useState, useEffect, useMemo } from 'react';
import { CreditCard, X, Check, AlertCircle } from 'lucide-react';
import { useSuperAdminPlans, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

interface ChangePlanModalProps {
  business: {
    id: string;
    name: string;
    planName?: string;
    plan?: any;
  } | null;
  isOpen: boolean;
  onClose: () => void;
  onConfirm?: (businessId: string, newPlan: any) => void;
}

export function ChangePlanModal({ business, isOpen, onClose, onConfirm }: ChangePlanModalProps) {
  const { data: plansData, isLoading } = useSuperAdminPlans();
  const { assignPlan, isAssigningPlan } = useSuperAdminMutations();

  const currentPlanName = business?.planName || (typeof business?.plan === 'string' ? business?.plan : 'Pro');

  const plans = useMemo(() => {
    if (plansData?.plans && plansData.plans.length > 0) {
      return plansData.plans;
    }
    return [
      { id: 'plan-starter', name: 'Starter', priceMonthly: 4999, maxStaffUsers: 1, description: 'Essential ordering and WhatsApp gateway' },
      { id: 'plan-pro', name: 'Pro', priceMonthly: 12999, maxStaffUsers: 5, description: 'Full AI automated bot and analytics' },
      { id: 'plan-business', name: 'Business', priceMonthly: 24999, maxStaffUsers: 99, description: 'Enterprise features and multi-store management' },
    ];
  }, [plansData]);

  const [selectedPlanId, setSelectedPlanId] = useState<string>('');

  useEffect(() => {
    if (plans && currentPlanName) {
      const match = plans.find((p: any) => p.name.toLowerCase() === currentPlanName.toLowerCase());
      if (match) {
        setSelectedPlanId(match.id);
      } else if (plans.length > 0) {
        setSelectedPlanId(plans[0].id);
      }
    }
  }, [business, plans, currentPlanName]);

  if (!isOpen || !business) return null;

  const handleAction = async () => {
    if (!selectedPlanId) return;
    try {
      await assignPlan({
        businessId: business.id,
        plan_id: selectedPlanId,
        billing_cycle: 'monthly',
        status: 'active',
      });
      const selectedPlanObj = plans.find((p: any) => p.id === selectedPlanId);
      if (onConfirm) {
        onConfirm(business.id, selectedPlanObj?.name || 'Pro');
      }
      onClose();
    } catch (err) {
      console.error('Failed to assign plan:', err);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-line space-y-5">
        <div className="flex items-center justify-between border-b border-line pb-3">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-accent-soft text-accent">
              <CreditCard className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-ink">Change Subscription Plan</h2>
              <p className="text-xs text-ink-muted">{business.name} (Current: {currentPlanName})</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-subtle hover:text-ink">
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="space-y-3">
          {isLoading ? (
            <div className="py-8 text-center text-xs text-ink-muted">Loading plans...</div>
          ) : plans.length === 0 ? (
            <div className="p-4 rounded-xl bg-warning-soft border border-warning/30 text-warning text-xs flex items-center gap-2">
              <AlertCircle className="w-4 h-4 shrink-0" />
              <span>No subscription plans are configured in the canonical backend. Plan changes cannot be applied.</span>
            </div>
          ) : (
            plans.map((p: any) => {
              const isSelected = selectedPlanId === p.id;
              const isCurrent = p.name.toLowerCase() === currentPlanName.toLowerCase();
              return (
                <div
                  key={p.id || p.name}
                  onClick={() => setSelectedPlanId(p.id)}
                  className={`p-3.5 rounded-xl border cursor-pointer transition-colors flex items-center justify-between ${
                    isSelected
                      ? 'border-accent bg-accent-soft/50 ring-1 ring-accent'
                      : 'border-line hover:border-line-strong bg-paper'
                  }`}
                >
                  <div>
                    <div className="flex items-center gap-2">
                      <span className="font-bold text-sm text-ink">{p.name} Plan</span>
                      {isCurrent && (
                        <span className="text-xs font-bold px-2 py-0.5 rounded bg-counter text-ink-muted border border-line">
                          Current
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-ink-muted mt-0.5">{p.description || ''}</p>
                  </div>
                  <div className="text-right shrink-0 ml-3">
                    <div className="font-bold text-sm text-ink">
                      Rs. {Number(p.priceMonthly || p.price_monthly || p.price || 0).toLocaleString()} <span className="text-xs font-normal text-ink-muted">/mo</span>
                    </div>
                    {p.maxStaffUsers && <div className="text-xs text-ink-muted">Up to {p.maxStaffUsers} staff</div>}
                  </div>
                </div>
              );
            })
          )}
        </div>

        <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-line">
          <button
            onClick={onClose}
            className="px-4 py-2 text-xs font-semibold text-ink-muted hover:text-ink bg-counter rounded-lg border border-line"
          >
            Cancel
          </button>
          <button
            onClick={handleAction}
            disabled={isAssigningPlan || plans.length === 0 || !selectedPlanId}
            className="px-4 py-2 text-xs font-semibold text-white bg-accent hover:bg-accent-strong rounded-lg flex items-center gap-1.5 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <Check className="w-4 h-4" />
            {isAssigningPlan ? 'Updating...' : 'Apply Plan Change'}
          </button>
        </div>
      </div>
    </div>
  );
}
