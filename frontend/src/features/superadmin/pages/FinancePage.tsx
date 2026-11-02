import { useEffect } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Badge } from '../../../components/ui/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import { AdminHeader } from '../components/AdminHeader';
import { FinanceCosts } from '../finance/FinanceCosts';
import { FinanceOverview } from '../finance/FinanceOverview';
import { FinancePayments } from '../finance/FinancePayments';
import { FinanceRestaurantBilling } from '../finance/FinanceRestaurantBilling';
import { FinanceSetup } from '../finance/FinanceSetup';

const financeSections = ['overview', 'restaurants', 'payments', 'costs', 'setup'] as const;
type FinanceSection = (typeof financeSections)[number];

const sectionLabels: Record<FinanceSection, string> = {
  overview: 'Overview',
  restaurants: 'Restaurant Billing',
  payments: 'Payments',
  costs: 'Costs',
  setup: 'Setup',
};

export function FinancePage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const rawSection = searchParams.get('section');

  // Backward-compatibility: redirect ?section=monthly to consolidated tabs with model=monthly
  useEffect(() => {
    if (searchParams.get('section') === 'monthly') {
      const next = new URLSearchParams(searchParams);
      const subTab = searchParams.get('sub_tab');
      if (subTab === 'payments') {
        next.set('section', 'payments');
      } else {
        next.set('section', 'overview');
      }
      next.set('model', 'monthly');
      next.delete('sub_tab');
      setSearchParams(next, { replace: true });
    }
  }, [searchParams, setSearchParams]);

  const activeSection: FinanceSection = financeSections.includes(rawSection as FinanceSection)
    ? (rawSection as FinanceSection)
    : 'overview';

  const setSection = (section: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('section', section);
    setSearchParams(next);
  };

  return (
    <div className="space-y-5">
      <AdminHeader
        title="Finance"
        subtitle="Revenue, restaurant billing, payments, and OrderPilot operating costs in one place."
        primaryAction={<Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-xs font-semibold text-emerald-700">Internal</Badge>}
      />

      <Tabs value={activeSection} onValueChange={setSection}>
        <div className="overflow-x-auto pb-1">
          <TabsList className="min-w-max justify-start bg-slate-100/80">
            {financeSections.map((section) => <TabsTrigger key={section} value={section}>{sectionLabels[section]}</TabsTrigger>)}
          </TabsList>
        </div>
        <TabsContent value="overview"><FinanceOverview /></TabsContent>
        <TabsContent value="restaurants"><FinanceRestaurantBilling /></TabsContent>
        <TabsContent value="payments"><FinancePayments /></TabsContent>
        <TabsContent value="costs"><FinanceCosts /></TabsContent>
        <TabsContent value="setup"><FinanceSetup /></TabsContent>
      </Tabs>
    </div>
  );
}
