import { useParams } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { FinanceNav } from '../finance/FinanceNav';
import { RestaurantFinanceProfile } from '../finance/profile/RestaurantFinanceProfile';

/** `/admin/finance/restaurants/:businessId` — one restaurant's full-page financial profile, under the same Finance navigation. */
export function RestaurantFinanceProfilePage() {
  const { businessId } = useParams<{ businessId: string }>();
  return (
    <div className="space-y-5">
      <AdminHeader title="Finance" subtitle="Money in, money owed, and what needs your attention." />
      <FinanceNav active="restaurants" />
      {businessId ? <RestaurantFinanceProfile key={businessId} businessId={businessId} /> : null}
    </div>
  );
}
