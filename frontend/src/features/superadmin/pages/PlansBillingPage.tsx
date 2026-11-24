import { useState, useMemo } from 'react';
import { CreditCard, CheckCircle2, XCircle, Settings2, Sparkles, Building2, RefreshCw, AlertCircle } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { BusinessTypeBadge } from '../components/BusinessTypeBadge';
import { useSuperAdminPlans } from '../../../hooks/useSuperAdmin';
import { MOCK_PLAN_FEATURES } from '../mock/mockAdminData';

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
    { key: 'actions', label: 'Actions' },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Plans & Billing"
        subtitle="Platform subscription tiers, feature entitlement matrix, and business billing contracts."
      />

      {plansList.length === 0 && !isLoading ? (
        <div className="bg-paper rounded-2xl border border-line p-8 text-center space-y-3">
          <AlertCircle className="w-8 h-8 text-warning mx-auto" />
          <h3 className="text-base font-bold text-ink">No billing plans configured</h3>
          <p className="text-xs text-ink-muted max-w-md mx-auto">
            There are currently no platform subscription tiers active. Configure canonical subscription plans in system settings.
          </p>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        {plansList.map((plan: any) => (
          <div
            key={plan.id}
            className={`bg-paper rounded-2xl border p-5 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4 relative ${
              plan.name === 'Pro' ? 'border-accent ring-1 ring-accent/40' : 'border-line'
            }`}
          >
            {plan.name === 'Pro' && (
              <span className="absolute -top-3 right-4 px-2.5 py-0.5 rounded-full text-xs font-bold bg-accent text-white">
                Most Popular
              </span>
            )}

            <div>
              <div className="flex items-center justify-between">
                <h3 className="text-lg font-bold text-ink">{plan.name}</h3>
                <span className="text-xs font-semibold px-2 py-0.5 rounded-lg bg-counter text-ink border border-line">
                  {plan.activeSubscribers ?? plan.activeBusinesses ?? 0} Stores
                </span>
              </div>
              <p className="text-xs text-ink-muted mt-1">{plan.description || `${plan.name} Tier`}</p>
            </div>

            <div className="pt-2 border-t border-line flex items-center justify-between">
              <div>
                <div className="text-2xl font-bold text-ink">
                  Rs. {(plan.price_monthly ?? plan.priceMonthly ?? plan.price ?? 0).toLocaleString()}{' '}
                  <span className="text-xs font-normal text-ink-muted">/ mo</span>
                </div>
                <p className="text-xs text-ink-muted mt-0.5">
                  Up to {plan.maxStaffUsers || 1} staff seats
                </p>
              </div>
              <span className="inline-flex items-center rounded-lg border border-line bg-counter px-2.5 py-1 text-xs font-semibold text-ink-muted">
                Read-only
              </span>
            </div>
          </div>
        ))}
      </div>
      )}

      {/* Feature Entitlement Matrix Table */}
      <div className="bg-paper rounded-2xl border border-line p-5 shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-4">
        <h2 className="text-base font-bold text-ink">Feature Entitlement Matrix</h2>
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-line text-xs font-bold text-ink-subtle bg-counter">
                <th className="py-3 px-4">Feature Name</th>
                <th className="py-3 px-4">Starter Plan</th>
                <th className="py-3 px-4 font-bold text-accent">Pro Plan</th>
                <th className="py-3 px-4">Business Plan</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {MOCK_PLAN_FEATURES.map((pf) => (
                <tr key={pf.featureKey} className="hover:bg-counter transition-colors">
                  <td className="py-3 px-4 font-semibold text-ink">{pf.featureName}</td>

                  {/* Starter */}
                  <td className="py-3 px-4 text-ink-muted">
                    {typeof pf.starter === 'boolean' ? (
                      pf.starter ? <CheckCircle2 className="w-4 h-4 text-accent-strong" /> : <XCircle className="w-4 h-4 text-ink-subtle" />
                    ) : (
                      <span>{pf.starter}</span>
                    )}
                  </td>

                  {/* Pro */}
                  <td className="py-3 px-4 font-semibold text-ink">
                    {typeof pf.pro === 'boolean' ? (
                      pf.pro ? <CheckCircle2 className="w-4 h-4 text-accent-strong" /> : <XCircle className="w-4 h-4 text-ink-subtle" />
                    ) : (
                      <span>{pf.pro}</span>
                    )}
                  </td>

                  {/* Business */}
                  <td className="py-3 px-4 font-semibold text-ink">
                    {typeof pf.business === 'boolean' ? (
                      pf.business ? <CheckCircle2 className="w-4 h-4 text-accent-strong" /> : <XCircle className="w-4 h-4 text-ink-subtle" />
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
          <h2 className="text-base font-bold text-ink">Active Business Subscriptions</h2>
          <div className="flex items-center gap-1.5 bg-paper border border-line rounded-xl p-1 text-xs">
            {(['all', 'active', 'trial', 'expired', 'cancelled'] as const).map((st) => (
              <button
                key={st}
                onClick={() => setSelectedSubStatus(st)}
                className={`px-2.5 py-1 rounded-lg capitalize font-semibold transition-colors ${
                  selectedSubStatus === st ? 'bg-ink text-white' : 'text-ink-muted hover:text-ink'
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
            <tr key={sub.id} className="hover:bg-counter transition-colors">
              <td className="px-4 py-3 font-semibold text-ink">
                <div
                  onClick={() => navigate(`/admin/businesses/${sub.businessId}`)}
                  className="hover:text-accent cursor-pointer font-bold flex items-center gap-2"
                >
                  <span>{sub.businessName}</span>
                  <BusinessTypeBadge type={sub.businessType} />
                </div>
              </td>
              <td className="px-4 py-3 font-bold text-ink">{sub.plan} Plan</td>
              <td className="px-4 py-3 font-bold text-ink">Rs. {sub.amount.toLocaleString()} / mo</td>
              <td className="px-4 py-3">
                <StatusBadge status={sub.status} />
              </td>
              <td className="px-4 py-3">
                <StatusBadge status={sub.paymentStatus} />
              </td>
              <td className="px-4 py-3 text-ink-muted">{sub.startedAt}</td>
              <td className="px-4 py-3 text-ink font-semibold">{sub.nextBillingAt}</td>
              <td className="px-4 py-3">
                <span className="inline-flex items-center rounded-lg border border-line bg-counter px-2.5 py-1 text-xs font-semibold text-ink-muted">
                  Disabled
                </span>
              </td>
            </tr>
          ))}
        </AdminDataTable>
      </div>

    </div>
  );
}

