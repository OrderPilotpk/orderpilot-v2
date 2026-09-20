import { useState, useMemo } from 'react';
import { CreditCard, CheckCircle2, XCircle, Settings2, Edit2, Sparkles, Building2, RefreshCw, AlertCircle } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { useSuperAdminPlans } from '../../../hooks/useSuperAdmin';
import { EditPlanModal } from '../modals/EditPlanModal';
import { ChangePlanModal } from '../modals/ChangePlanModal';

export function PlansBillingPage() {
  const navigate = useNavigate();
  const [selectedSubStatus, setSelectedSubStatus] = useState<'all' | 'active' | 'trial' | 'expired' | 'cancelled'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  // Modal States
  const [editingPlan, setEditingPlan] = useState<any | null>(null);
  const [changingPlanBusiness, setChangingPlanBusiness] = useState<any | null>(null);

  // Real API Query
  const { data: apiResponse, isLoading } = useSuperAdminPlans();

  const plansList = useMemo(() => {
    if (apiResponse?.plans && Array.isArray(apiResponse.plans)) {
      return apiResponse.plans;
    }
    return [];
  }, [apiResponse]);

  const subscriptionsList = useMemo(() => {
    if (apiResponse?.subscriptions && Array.isArray(apiResponse.subscriptions)) {
      return apiResponse.subscriptions.map((s: any) => ({
        id: s.id,
        businessId: s.businessId,
        businessName: s.businessName,
        businessType: (s.businessType || 'restaurant') as any,
        plan: s.planName || 'Unassigned',
        amount: s.amount ?? 0,
        status: (s.status || 'suspended') as any,
        paymentStatus: s.paymentStatus || 'pending',
        startedAt: s.joinedAt || 'N/A',
        nextBillingAt: s.nextBillingDate || 'N/A',
      }));
    }
    return [];
  }, [apiResponse]);

  const filteredSubscriptions = useMemo(() => {
    if (selectedSubStatus === 'all') return subscriptionsList;
    return subscriptionsList.filter((s) => s.status === selectedSubStatus);
  }, [subscriptionsList, selectedSubStatus]);

  const subColumns = [
    { key: 'business', label: 'Business' },
    { key: 'plan', label: 'Plan' },
    { key: 'amount', label: 'Monthly Amount' },
    { key: 'status', label: 'Subscription Status' },
    { key: 'payment', label: 'Payment Status' },
    { key: 'started', label: 'Started On' },
    { key: 'next_billing', label: 'Next Billing' },
    { key: 'actions', label: 'Actions' },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Plans & Billing"
        subtitle="Platform subscription tiers, feature entitlement matrix, and business billing contracts."
      />

      {plansList.length === 0 && !isLoading ? (
        <div className="bg-white rounded-2xl border border-slate-200/80 p-8 shadow-xs text-center space-y-3">
          <AlertCircle className="w-8 h-8 text-amber-500 mx-auto" />
          <h3 className="text-base font-bold text-slate-900">No billing plans configured</h3>
          <p className="text-xs text-slate-500 max-w-md mx-auto">
            There are currently no platform subscription tiers active. Configure canonical subscription plans in system settings.
          </p>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        {plansList.map((plan: any) => (
          <div
            key={plan.id}
            className={`bg-white rounded-2xl border p-5 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4 relative ${
              plan.name === 'Pro' ? 'border-[#16A34A] ring-1 ring-[#16A34A]/40' : 'border-slate-200/80'
            }`}
          >
            {plan.name === 'Pro' && (
              <span className="absolute -top-3 right-4 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#16A34A] text-white uppercase tracking-wider shadow-xs">
                Most Popular
              </span>
            )}

            <div>
              <div className="flex items-center justify-between">
                <h3 className="text-lg font-bold text-slate-900">{plan.name}</h3>
                <span className="text-xs font-semibold px-2 py-0.5 rounded-lg bg-slate-100 text-slate-700 border border-slate-200">
                  {plan.activeSubscribers ?? plan.activeBusinesses ?? 0} Stores
                </span>
              </div>
              <p className="text-xs text-slate-500 mt-1">{plan.description || `${plan.name} Tier`}</p>
            </div>

            <div className="pt-2 border-t border-slate-100 flex items-center justify-between">
              <div>
                <div className="text-2xl font-bold text-slate-900">
                  Rs. {(plan.price_monthly ?? plan.priceMonthly ?? plan.price ?? 0).toLocaleString()}{' '}
                  <span className="text-xs font-normal text-slate-500">/ mo</span>
                </div>
                <p className="text-[11px] text-slate-500 mt-0.5">
                  Up to {plan.maxStaffUsers || 1} staff seats
                </p>
              </div>
              <button
                onClick={() => setEditingPlan(plan)}
                className="p-2 rounded-xl text-slate-500 hover:text-[#16A34A] hover:bg-emerald-50 border border-slate-200 transition-colors"
                title="Edit Plan Price & Limits"
              >
                <Edit2 className="w-4 h-4" />
              </button>
            </div>
          </div>
        ))}
      </div>
      )}

      {/* Feature Entitlement Matrix Table */}
      <div className="bg-white rounded-2xl border border-slate-200/80 p-5 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
        <h2 className="text-base font-bold text-slate-900">Feature Entitlement Matrix</h2>
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-slate-200/80 text-[11px] font-bold uppercase text-slate-400 bg-slate-50/70">
                <th className="py-3 px-4">Feature Name</th>
                <th className="py-3 px-4">Starter Plan</th>
                <th className="py-3 px-4 font-bold text-[#16A34A]">Pro Plan</th>
                <th className="py-3 px-4">Business Plan</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {MOCK_PLAN_FEATURES.map((pf) => (
                <tr key={pf.featureKey} className="hover:bg-slate-50/50 transition-colors">
                  <td className="py-3 px-4 font-semibold text-slate-900">{pf.featureName}</td>

                  {/* Starter */}
                  <td className="py-3 px-4 text-slate-500">
                    {typeof pf.starter === 'boolean' ? (
                      pf.starter ? <CheckCircle2 className="w-4 h-4 text-emerald-600" /> : <XCircle className="w-4 h-4 text-slate-300" />
                    ) : (
                      <span>{pf.starter}</span>
                    )}
                  </td>

                  {/* Pro */}
                  <td className="py-3 px-4 font-semibold text-slate-900">
                    {typeof pf.pro === 'boolean' ? (
                      pf.pro ? <CheckCircle2 className="w-4 h-4 text-emerald-600" /> : <XCircle className="w-4 h-4 text-slate-300" />
                    ) : (
                      <span>{pf.pro}</span>
                    )}
                  </td>

                  {/* Business */}
                  <td className="py-3 px-4 font-semibold text-slate-900">
                    {typeof pf.business === 'boolean' ? (
                      pf.business ? <CheckCircle2 className="w-4 h-4 text-emerald-600" /> : <XCircle className="w-4 h-4 text-slate-300" />
                    ) : (
                      <span>{pf.business}</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
>>>>>>> main
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
          {plansList.map((plan: any) => (
            <div
              key={plan.id}
              className={`bg-white rounded-2xl border p-5 shadow-xs space-y-4 relative ${
                plan.name === 'Pro' ? 'border-brand-primary ring-1 ring-brand-primary/40' : 'border-brand-border/80'
              }`}
            >
              {plan.name === 'Pro' && (
                <span className="absolute -top-3 right-4 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-brand-primary text-white uppercase tracking-wider shadow-xs">
                  Most Popular
                </span>
              )}

              <div>
                <div className="flex items-center justify-between">
                  <h3 className="text-lg font-bold text-brand-navy">{plan.name}</h3>
                  <span className="text-xs font-semibold px-2 py-0.5 rounded bg-brand-bg text-brand-navy border border-brand-border">
                    {plan.activeSubscribers ?? plan.activeBusinesses ?? 0} Stores
                  </span>
                </div>
                <p className="text-xs text-brand-muted mt-1">{plan.description || `${plan.name} Tier`}</p>
              </div>

              <div className="pt-2 border-t border-brand-border/50">
                <div className="text-2xl font-bold text-brand-navy">
                  Rs. {(plan.priceMonthly || plan.price || 0).toLocaleString()}{' '}
                  <span className="text-xs font-normal text-brand-muted">/ month</span>
                </div>
                {Array.isArray(plan.features) && (
                  <ul className="mt-3 space-y-1 text-xs text-brand-muted">
                    {plan.features.map((feat: string, idx: number) => (
                      <li key={idx} className="flex items-center gap-1.5">
                        <span className="w-1.5 h-1.5 rounded-full bg-brand-primary" />
                        {feat}
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </div>
          ))}
        </div>
      )}

      {/* Subscriptions Table */}
      <div className="space-y-3">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <h2 className="text-base font-bold text-slate-900">Active Business Subscriptions</h2>
          <div className="flex items-center gap-1.5 bg-white border border-slate-200 rounded-xl p-1 text-xs">
            {(['all', 'active', 'trial', 'expired', 'cancelled'] as const).map((st) => (
              <button
                key={st}
                onClick={() => setSelectedSubStatus(st)}
                className={`px-2.5 py-1 rounded-lg capitalize font-semibold transition-colors ${
                  selectedSubStatus === st ? 'bg-slate-900 text-white' : 'text-slate-500 hover:text-slate-900'
                }`}
              >
                {st}
              </button>
            ))}
          </div>
        </div>

        <AdminDataTable
          columns={subColumns}
          isEmpty={filteredSubscriptions.length === 0}
          totalItems={filteredSubscriptions.length}
          currentPage={currentPage}
          totalPages={1}
          onPageChange={setCurrentPage}
        >
          {filteredSubscriptions.map((sub) => (
            <tr key={sub.id} className="hover:bg-slate-50/60 transition-colors">
              <td className="px-4 py-3 font-semibold text-slate-900">
                <div
                  onClick={() => navigate(`/admin/businesses/${sub.businessId}`)}
                  className="hover:text-[#16A34A] cursor-pointer font-bold flex items-center gap-2"
                >
                  <span>{sub.businessName}</span>
                  <BusinessTypeBadge type={sub.businessType} />
                </div>
              </td>
              <td className="px-4 py-3 font-bold text-purple-700">{sub.plan} Plan</td>
              <td className="px-4 py-3 font-bold text-slate-900">Rs. {sub.amount.toLocaleString()} / mo</td>
              <td className="px-4 py-3">
                <StatusBadge status={sub.status} />
              </td>
              <td className="px-4 py-3">
                <StatusBadge status={sub.paymentStatus} />
              </td>
              <td className="px-4 py-3 text-slate-500">{sub.startedAt}</td>
              <td className="px-4 py-3 text-slate-900 font-semibold">{sub.nextBillingAt}</td>
              <td className="px-4 py-3">
                <button
                  onClick={() => setChangingPlanBusiness({ id: sub.businessId, name: sub.businessName, planName: sub.plan })}
                  className="px-2.5 py-1 text-xs font-semibold text-[#16A34A] bg-emerald-50 hover:bg-emerald-100 rounded-lg border border-emerald-200 transition-colors"
                >
                  Change Plan
                </button>
              </td>
            </tr>
          ))}
        </AdminDataTable>
      </div>

      {/* Edit Plan Modal */}
      <EditPlanModal
        plan={editingPlan}
        isOpen={Boolean(editingPlan)}
        onClose={() => setEditingPlan(null)}
      />

      {/* Change Plan Modal */}
      <ChangePlanModal
        business={changingPlanBusiness}
        isOpen={Boolean(changingPlanBusiness)}
        onClose={() => setChangingPlanBusiness(null)}
      />
    </div>
  );
}

