import { Link, Navigate, useSearchParams } from 'react-router-dom';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { restaurantProfilePath } from './financeRoutes';
import { PaygRestaurants } from './payg/PaygRestaurants';

/**
 * Restaurants: one place to find any restaurant's financial state. Every restaurant is on pay-as-you-go (weekly billing has been retired),
 * so this is a single server-paged list with search, state and attention filters and sorting. Nothing is added up across the page.
 */
export function FinanceRestaurantsDirectory() {
  const [params] = useSearchParams();
  const businessId = params.get('business_id');
  // Older links (`business_id` without a tab) still land on the restaurant's profile.
  if (businessId) return <Navigate to={restaurantProfilePath(businessId)} replace />;

  return (
    <div className="space-y-4" data-testid="restaurants-directory">
      <FinanceSectionHeader
        title="Restaurants"
        purpose="Find a restaurant and open its financial profile: trial, wallet, pricing and what needs attention."
        actions={<Link to="/admin/finance?section=incidents" className="text-sm font-medium text-accent-strong hover:underline" data-testid="incident-history-link">Incident history</Link>}
      />
      <p className="text-xs text-ink-muted" data-testid="model-note">Wallet-backed restaurants: a free trial, then commission taken from their wallet per completed order.</p>
      <PaygRestaurants />
    </div>
  );
}
