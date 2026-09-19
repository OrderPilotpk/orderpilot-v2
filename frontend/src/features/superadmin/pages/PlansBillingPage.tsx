import { useState, useMemo } from 'react';
import { CreditCard, AlertCircle } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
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
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Plans & Billing"
        subtitle="Platform subscription tiers, feature matrix, and business billing contracts."
      />

      {/* Plan Tiers Cards */}
      {plansList.length === 0 && !isLoading ? (
        <div className="bg-white rounded-2xl border border-brand-border/80 p-8 shadow-xs text-center space-y-3">
          <AlertCircle className="w-8 h-8 text-amber-500 mx-auto" />
          <h3 className="text-base font-bold text-brand-navy">No billing plans configured</h3>
          <p className="text-xs text-brand-muted max-w-md mx-auto">
            There are currently no platform subscription tiers active. Configure canonical subscription plans in system settings.
          </p>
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
              <td className="px-4 py-3 font-bold text-purple-700">{sub.plan}</td>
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

