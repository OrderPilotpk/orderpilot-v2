import { useQuery } from '@tanstack/react-query';
import { Link, Navigate, useSearchParams } from 'react-router-dom';
import { prepaidAdminApi } from '../api/prepaidAdminApi';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { LegacyRestaurantsList } from './FinanceRestaurantBilling';
import { restaurantProfilePath } from './financeRoutes';
import { PaygRestaurants } from './payg/PaygRestaurants';

type Model = 'payg' | 'legacy';

/**
 * Restaurants: one place to find any restaurant's financial state. The server has no list that merges the two billing models (pay-as-you-go
 * restaurants and legacy weekly billing are read from different endpoints), so the model is a single choice at the top, not a tab hierarchy:
 * each list is complete and server-paged within its own model, and nothing is added up across them.
 */
export function FinanceRestaurantsDirectory() {
  const [params, setParams] = useSearchParams();
  const businessId = params.get('business_id');
  const overview = useQuery({ queryKey: ['payg-overview'], queryFn: () => prepaidAdminApi.overview(), staleTime: 60_000 });
  const counts = overview.data?.cohorts;
  // Older links (`business_id` without a tab, `balance=overdue`, `pcohort=…`) still land on the right list or profile.
  if (businessId) return <Navigate to={restaurantProfilePath(businessId)} replace />;
  const model: Model = params.get('model') === 'legacy' || (!params.get('model') && params.get('balance')) ? 'legacy' : 'payg';

  const choose = (next: Model) => { if (next !== model) setParams(new URLSearchParams({ section: 'restaurants', model: next })); };
  const option = (value: Model, label: string, count: number | undefined) => (
    <button
      key={value} type="button" aria-pressed={model === value} onClick={() => choose(value)} data-testid={`model-${value}`}
      className={`rounded-md px-3 py-1.5 text-sm font-medium ${model === value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}
    >
      {label}{count !== undefined ? <span className={`ml-1.5 text-xs ${model === value ? 'text-white/70' : 'text-slate-400'}`}>{count}</span> : null}
    </button>
  );

  return (
    <div className="space-y-4" data-testid="restaurants-directory">
      <FinanceSectionHeader
        title="Restaurants"
        purpose="Find a restaurant and open its financial profile: billing model, wallet or amount due, pricing and what needs attention."
        actions={model === 'payg' ? <Link to="/admin/finance?section=incidents" className="text-sm font-medium text-emerald-700 hover:underline" data-testid="incident-history-link">Incident history</Link> : undefined}
      />
      <div className="flex flex-wrap items-center gap-3">
        <div role="group" aria-label="Billing model" className="inline-flex rounded-lg border border-slate-200 bg-white p-0.5">
          {option('payg', 'Pay-as-you-go', counts?.payg_total)}
          {option('legacy', 'Legacy weekly billing', counts?.legacy_weekly)}
        </div>
        <p className="text-xs text-slate-500" data-testid="model-note">
          {model === 'payg'
            ? 'Wallet-backed restaurants: a free trial, then commission taken from their wallet per completed order.'
            : 'Restaurants billed on weekly statements. They owe what is on their finalized bills; they have no wallet.'}
        </p>
      </div>
      {model === 'payg' ? <PaygRestaurants /> : <LegacyRestaurantsList />}
    </div>
  );
}
