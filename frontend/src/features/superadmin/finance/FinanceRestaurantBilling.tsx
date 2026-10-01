import { useNavigate } from 'react-router-dom';
import { FinanceFoundationState } from './FinanceFoundationState';

export function FinanceRestaurantBilling() {
  const navigate = useNavigate();

  return <FinanceFoundationState title="Restaurant Billing" description="Weekly restaurant charges, bills, balances, and payment status will live here." actions={[{ label: 'Open current Commercial Billing', onClick: () => navigate('/admin/commercial-billing') }]} />;
}
