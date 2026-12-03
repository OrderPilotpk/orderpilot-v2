import { useState, useEffect } from 'react';
import { Settings2, X, Check } from 'lucide-react';
import { useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

interface EditPlanModalProps {
  plan: {
    id: string;
    name: string;
    priceMonthly: number;
    maxStaffUsers: number;
    description: string;
  } | null;
  isOpen: boolean;
  onClose: () => void;
}

export function EditPlanModal({ plan, isOpen, onClose }: EditPlanModalProps) {
  const { updatePlan, isUpdatingPlan } = useSuperAdminMutations();

  const [priceMonthly, setPriceMonthly] = useState<number>(plan?.priceMonthly || (plan as any)?.price_monthly || 0);
  const [maxStaffUsers, setMaxStaffUsers] = useState<number>(plan?.maxStaffUsers || (plan as any)?.max_staff_users || 1);
  const [description, setDescription] = useState<string>(plan?.description || '');

  useEffect(() => {
    if (plan) {
      setPriceMonthly(plan.priceMonthly || (plan as any)?.price_monthly || 0);
      setMaxStaffUsers(plan.maxStaffUsers || (plan as any)?.max_staff_users || 1);
      setDescription(plan.description || '');
    }
  }, [plan]);

  if (!isOpen || !plan) return null;

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await updatePlan({
        id: plan.id,
        price_monthly: priceMonthly,
        max_staff_users: maxStaffUsers,
        description,
      });
      onClose();
    } catch (err) {
      console.error('Failed to update plan:', err);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-md w-full p-6 shadow-2xl border border-line space-y-5">
        <div className="flex items-center justify-between border-b border-line pb-3">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-accent-soft text-accent">
              <Settings2 className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-ink">Edit {plan.name} Plan</h2>
              <p className="text-xs text-ink-muted">Update pricing and seat limits</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-subtle hover:text-ink">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSave} className="space-y-4">
          <div>
            <label className="text-xs font-bold text-ink-muted block mb-1.5">
              Monthly Price (PKR)
            </label>
            <input
              type="number"
              min="0"
              value={priceMonthly}
              onChange={(e) => setPriceMonthly(Number(e.target.value))}
              className="w-full h-11 px-3 rounded-xl border border-line text-ink text-sm font-semibold focus:border-accent focus:ring-1 focus:ring-accent"
              required
            />
          </div>

          <div>
            <label className="text-xs font-bold text-ink-muted block mb-1.5">
              Staff User Seats Included
            </label>
            <input
              type="number"
              min="1"
              max="999"
              value={maxStaffUsers}
              onChange={(e) => setMaxStaffUsers(Number(e.target.value))}
              className="w-full h-11 px-3 rounded-xl border border-line text-ink text-sm font-semibold focus:border-accent focus:ring-1 focus:ring-accent"
              required
            />
          </div>

          <div>
            <label className="text-xs font-bold text-ink-muted block mb-1.5">
              Plan Description
            </label>
            <textarea
              rows={2}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              className="w-full p-3 rounded-xl border border-line text-ink text-xs font-normal focus:border-accent focus:ring-1 focus:ring-accent"
            />
          </div>

          <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-line">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 text-xs font-semibold text-ink-muted hover:text-ink bg-counter rounded-lg border border-line"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={isUpdatingPlan}
              className="px-4 py-2 text-xs font-semibold text-white bg-accent hover:bg-accent-strong rounded-lg flex items-center gap-1.5 disabled:opacity-50"
            >
              <Check className="w-4 h-4" />
              {isUpdatingPlan ? 'Saving...' : 'Save Plan Changes'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
