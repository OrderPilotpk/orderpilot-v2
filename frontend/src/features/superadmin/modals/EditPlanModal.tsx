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
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-slate-200/80 space-y-5">
        <div className="flex items-center justify-between border-b border-slate-100 pb-3">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-emerald-50 text-[#16A34A]">
              <Settings2 className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-slate-900">Edit {plan.name} Plan</h2>
              <p className="text-xs text-slate-500">Update pricing and seat limits</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-slate-400 hover:text-slate-700">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSave} className="space-y-4">
          <div>
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
              Monthly Price (PKR)
            </label>
            <input
              type="number"
              min="0"
              value={priceMonthly}
              onChange={(e) => setPriceMonthly(Number(e.target.value))}
              className="w-full h-11 px-3 rounded-xl border border-slate-200 text-slate-900 text-sm font-semibold focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              required
            />
          </div>

          <div>
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
              Staff User Seats Included
            </label>
            <input
              type="number"
              min="1"
              max="999"
              value={maxStaffUsers}
              onChange={(e) => setMaxStaffUsers(Number(e.target.value))}
              className="w-full h-11 px-3 rounded-xl border border-slate-200 text-slate-900 text-sm font-semibold focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
              required
            />
          </div>

          <div>
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
              Plan Description
            </label>
            <textarea
              rows={2}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              className="w-full p-3 rounded-xl border border-slate-200 text-slate-900 text-xs font-normal focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
            />
          </div>

          <div className="flex items-center justify-end gap-2.5 pt-3 border-t border-slate-100">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 text-xs font-semibold text-slate-600 hover:text-slate-900 bg-slate-100 rounded-xl border border-slate-200"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={isUpdatingPlan}
              className="px-4 py-2 text-xs font-semibold text-white bg-[#16A34A] hover:bg-[#15803D] rounded-xl shadow-xs flex items-center gap-1.5 disabled:opacity-50"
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
