import { useState, useMemo } from 'react';
import { CreditCard, CheckCircle2, XCircle, Sparkles, Building2, RefreshCw } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { MOCK_PLAN_FEATURES } from '../mock/mockAdminData';
import { useSuperAdminPlans } from '../../../hooks/useSuperAdmin';

export function PlansBillingPage() {
  const navigate = useNavigate();
  const [selectedSubStatus, setSelectedSubStatus] = useState<'all' | 'active' | 'trial' | 'expired' | 'cancelled'>('all');
  const [currentPage, setCurrentPage] = useState(1);

  // Real API Query
  const { data: apiResponse, isLoading } = useSuperAdminPlans();

  const plansList = useMemo(() => {
    if (apiResponse?.plans && Array.isArray(apiResponse.plans)) {
      return apiResponse.plans;
    }
    return [
      { id: 'plan-starter', name: 'Starter', priceMonthly: 4999, description: 'Essential ordering and WhatsApp gateway', activeBusinesses: 0, maxStaffUsers: 1 },
      { id: 'plan-pro', name: 'Pro', priceMonthly: 12999, description: 'Full AI automated bot and analytics', activeBusinesses: 0, maxStaffUsers: 5 },
      { id: 'plan-business', name: 'Business', priceMonthly: 24999, description: 'Enterprise features and multi-store management', activeBusinesses: 0, maxStaffUsers: 99 },
    ];
  }, [apiResponse]);

  const subscriptionsList = useMemo(() => {
    if (apiResponse?.subscriptions && Array.isArray(apiResponse.subscriptions)) {
      return apiResponse.subscriptions.map((s: any) => ({
        id: s.id,
        businessId: s.businessId,
        businessName: s.businessName,
        businessType: 'restaurant' as const,
        plan: s.planName || 'Pro',
        amount: s.amount || 12999,
        status: (s.status || 'active') as any,
        paymentStatus: 'paid' as const,
        startedAt: s.joinedAt || 'Recent',
        nextBillingAt: s.nextBillingDate || 'In 30 days',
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
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Plans & Billing"
        subtitle="Platform subscription tiers, feature matrix, and business billing contracts."
      />

      {/* Plan Tiers Cards */}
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
              <p className="text-[11px] text-brand-muted mt-0.5">Staff user seats included</p>
            </div>
          </div>
        ))}
      </div>

      {/* Feature Entitlement Matrix Table */}
      <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4">
        <h2 className="text-base font-bold text-brand-navy">Feature Comparison Matrix</h2>
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-brand-border text-[11px] font-bold uppercase text-brand-muted">
                <th className="py-3 px-4">Feature Name</th>
                <th className="py-3 px-4">Starter Plan</th>
                <th className="py-3 px-4 font-bold text-brand-primary">Pro Plan</th>
                <th className="py-3 px-4">Business Plan</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-brand-border/50">
              {MOCK_PLAN_FEATURES.map((pf) => (
                <tr key={pf.featureKey} className="hover:bg-brand-bg/40">
                  <td className="py-3 px-4 font-semibold text-brand-navy">{pf.featureName}</td>

                  {/* Starter */}
                  <td className="py-3 px-4 text-brand-muted">
                    {typeof pf.starter === 'boolean' ? (
                      pf.starter ? <CheckCircle2 className="w-4 h-4 text-emerald-600" /> : <XCircle className="w-4 h-4 text-slate-300" />
                    ) : (
                      <span>{pf.starter}</span>
                    )}
                  </td>

                  {/* Pro */}
                  <td className="py-3 px-4 font-semibold text-brand-navy">
                    {typeof pf.pro === 'boolean' ? (
                      pf.pro ? <CheckCircle2 className="w-4 h-4 text-emerald-600" /> : <XCircle className="w-4 h-4 text-slate-300" />
                    ) : (
                      <span>{pf.pro}</span>
                    )}
                  </td>

                  {/* Business */}
                  <td className="py-3 px-4 font-semibold text-brand-navy">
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
        </div>
      </div>

      {/* Subscriptions Table */}
      <div className="space-y-3">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <h2 className="text-base font-bold text-brand-navy">Active Business Subscriptions</h2>
          <div className="flex items-center gap-1.5 bg-white border border-brand-border rounded-lg p-1 text-xs">
            {(['all', 'active', 'trial', 'expired', 'cancelled'] as const).map((st) => (
              <button
                key={st}
                onClick={() => setSelectedSubStatus(st)}
                className={`px-2.5 py-1 rounded-md capitalize font-semibold transition-colors ${
                  selectedSubStatus === st ? 'bg-brand-navy text-white' : 'text-brand-muted hover:text-brand-navy'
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
            <tr key={sub.id} className="hover:bg-brand-bg/50 transition-colors">
              <td className="px-4 py-3 font-semibold text-brand-navy">
                <div
                  onClick={() => navigate(`/admin/businesses/${sub.businessId}`)}
                  className="hover:text-brand-primary cursor-pointer font-bold flex items-center gap-2"
                >
                  <span>{sub.businessName}</span>
                  <BusinessTypeBadge type={sub.businessType} />
                </div>
              </td>
              <td className="px-4 py-3 font-bold text-purple-700">{sub.plan} Plan</td>
              <td className="px-4 py-3 font-bold text-brand-navy">Rs. {sub.amount.toLocaleString()} / mo</td>
              <td className="px-4 py-3">
                <StatusBadge status={sub.status} />
              </td>
              <td className="px-4 py-3">
                <StatusBadge status={sub.paymentStatus} />
              </td>
              <td className="px-4 py-3 text-brand-muted">{sub.startedAt}</td>
              <td className="px-4 py-3 text-brand-navy font-semibold">{sub.nextBillingAt}</td>
            </tr>
          ))}
        </AdminDataTable>
      </div>
    </div>
  );
}
