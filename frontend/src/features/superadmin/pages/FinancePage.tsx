import { useSearchParams } from 'react-router-dom';
import { Badge } from '../../../components/ui/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import { AdminHeader } from '../components/AdminHeader';
import { FinanceCosts } from '../finance/FinanceCosts';
import { FinanceOverview } from '../finance/FinanceOverview';
import { FinancePayments } from '../finance/FinancePayments';
import { FinanceRestaurantBilling } from '../finance/FinanceRestaurantBilling';
import { FinanceSetup } from '../finance/FinanceSetup';
import { FinanceWalletTopUps } from '../finance/FinanceWalletTopUps';
import { PaygControl } from '../finance/payg/PaygControl';

const financeSections = ['overview', 'restaurants', 'payments', 'wallet-topups', 'payg', 'costs', 'setup'] as const;
type FinanceSection = (typeof financeSections)[number];

const sectionLabels: Record<FinanceSection, string> = {
  overview: 'Overview',
  restaurants: 'Restaurant Billing',
  payments: 'Weekly Payments',
  'wallet-topups': 'Wallet Top-ups',
  payg: 'PAYG',
  costs: 'Costs',
  setup: 'Setup',
};

// Claim queues that can be narrowed to one restaurant. Only between these is a restaurant filter carried over.
const restaurantScopedSections: readonly FinanceSection[] = ['payments', 'wallet-topups'];

/** The next URL for a section switch: the section alone, plus business_id only when moving between restaurant-scoped queues. */
export function financeSectionParams(current: URLSearchParams, from: FinanceSection, to: FinanceSection): URLSearchParams {
  const next = new URLSearchParams({ section: to });
  const businessId = current.get('business_id');
  if (businessId && restaurantScopedSections.includes(from) && restaurantScopedSections.includes(to)) next.set('business_id', businessId);
  return next;
}

export function FinancePage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const rawSection = searchParams.get('section');
  const activeSection: FinanceSection = financeSections.includes(rawSection as FinanceSection)
    ? (rawSection as FinanceSection)
    : 'overview';

  return (
    <div className="space-y-5">
      <AdminHeader
        title="Finance"
        subtitle="Weekly billing, prepaid wallets, payments, and metered AI provider costs in one place."
        primaryAction={<Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-xs font-semibold text-emerald-700">Internal</Badge>}
      />

      <Tabs value={activeSection} onValueChange={(section) => setSearchParams(financeSectionParams(searchParams, activeSection, section as FinanceSection))}>
        <div className="overflow-x-auto pb-1">
          <TabsList className="min-w-max justify-start bg-slate-100/80">
            {financeSections.map((section) => <TabsTrigger key={section} value={section}>{sectionLabels[section]}</TabsTrigger>)}
          </TabsList>
        </div>
        <TabsContent value="overview"><FinanceOverview /></TabsContent>
        <TabsContent value="restaurants"><FinanceRestaurantBilling /></TabsContent>
        <TabsContent value="payments"><FinancePayments /></TabsContent>
        <TabsContent value="wallet-topups"><FinanceWalletTopUps /></TabsContent>
        <TabsContent value="payg"><PaygControl /></TabsContent>
        <TabsContent value="costs"><FinanceCosts /></TabsContent>
        <TabsContent value="setup"><FinanceSetup /></TabsContent>
      </Tabs>
    </div>
  );
}
