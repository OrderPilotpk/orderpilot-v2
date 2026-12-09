import { Navigate, useSearchParams } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { FinanceCosts } from '../finance/FinanceCosts';
import { FinanceNav } from '../finance/FinanceNav';
import { FinanceOverview } from '../finance/FinanceOverview';
import { FinanceRestaurantsDirectory } from '../finance/FinanceRestaurantsDirectory';
import { FinanceSettings } from '../finance/FinanceSettings';
import { FinanceTransactions } from '../finance/FinanceTransactions';
import { FinanceWalletTopUps } from '../finance/FinanceWalletTopUps';
import { FINANCE_SECTIONS, resolveFinanceRedirect, type FinanceSection } from '../finance/financeRoutes';
import { FinanceWhatsApp } from '../finance/FinanceWhatsApp';
import { PlanBuilder } from '../finance/plans/PlanBuilder';
import { SubscriptionPayments } from '../finance/subscriptions/SubscriptionPayments';
import { PaygIncidents } from '../finance/payg/PaygIncidents';

/**
 * SuperAdmin Finance. One level of navigation (see financeRoutes.ts), one destination per administrator goal. Links of the previous
 * layout (`?section=payments`, `?section=payg&payg=…`, drawer deep links…) are redirected to their new home.
 */
export function FinancePage() {
  const [searchParams] = useSearchParams();
  const redirect = resolveFinanceRedirect(searchParams);
  if (redirect) return <Navigate to={redirect} replace />;

  const raw = searchParams.get('section');
  const section: FinanceSection = (FINANCE_SECTIONS as readonly string[]).includes(raw ?? '') ? (raw as FinanceSection) : 'overview';

  return (
    <div className="space-y-5">
      <AdminHeader title="Finance" subtitle="Money in, money owed, and what needs your attention." />
      <FinanceNav active={section} />
      <div data-testid={`finance-section-${section}`}>
        {section === 'overview' && <FinanceOverview />}
        {section === 'restaurants' && <FinanceRestaurantsDirectory />}
        {section === 'wallets' && <FinanceWalletTopUps />}
        {section === 'transactions' && <FinanceTransactions />}
        {section === 'subscriptions' && <SubscriptionPayments />}
        {section === 'whatsapp' && <FinanceWhatsApp />}
        {section === 'ai-costs' && <FinanceCosts />}
        {section === 'plans' && <PlanBuilder />}
        {section === 'settings' && <FinanceSettings />}
        {section === 'incidents' && <PaygIncidents />}
      </div>
    </div>
  );
}
