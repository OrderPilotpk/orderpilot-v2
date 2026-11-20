import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const sidebar = readFileSync(new URL('../features/superadmin/components/AdminSidebar.tsx', import.meta.url), 'utf8');
const router = readFileSync(new URL('../app/router.tsx', import.meta.url), 'utf8');
const financeOverview = readFileSync(new URL('../features/superadmin/finance/FinanceOverview.tsx', import.meta.url), 'utf8');
const read = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');
const financeRestaurantBilling = read('../features/superadmin/finance/FinanceRestaurantBilling.tsx');
// The restaurant's financial profile page and the sections it is built from.
const restaurantSheet = read('../features/superadmin/finance/RestaurantBillingSections.tsx') + read('../features/superadmin/finance/profile/RestaurantFinanceProfile.tsx');
const weeklyBillDialog = readFileSync(new URL('../features/superadmin/finance/WeeklyBillDetailDialog.tsx', import.meta.url), 'utf8');
const financeSetup = readFileSync(new URL('../features/superadmin/finance/LegacyWeeklyPolicySection.tsx', import.meta.url), 'utf8');
const financePayments = readFileSync(new URL('../features/superadmin/finance/FinancePayments.tsx', import.meta.url), 'utf8');
const aiPage = readFileSync(new URL('../features/superadmin/pages/AiUsageMonitoringPage.tsx', import.meta.url), 'utf8');
const plans = readFileSync(new URL('../features/superadmin/pages/PlansBillingPage.tsx', import.meta.url), 'utf8');
const aiApi = readFileSync(new URL('../features/superadmin/ai/api/adminAiApi.ts', import.meta.url), 'utf8');
const commercialApi = readFileSync(new URL('../features/superadmin/api/commercialBillingAdminApi.ts', import.meta.url), 'utf8');
const platformSettings = readFileSync(new URL('../features/superadmin/pages/PlatformSettingsPage.tsx', import.meta.url), 'utf8');

describe('billing refactor phase 6 product surface', () => {
  it('separates Commercial Billing from AI Monitoring in navigation and routing', () => {
    expect(sidebar).toContain('Finance');
    expect(sidebar).toContain('AI Monitoring');
    expect(router).toContain("path: 'commercial-billing'");
    expect(router).toContain("path: 'finance'");
    expect(aiPage).toContain('AI Monitoring');
  });

  it('renders real commercial KPI and Finance workspace accounting concepts', () => {
    expect(financeOverview).toContain('active_billed_businesses');
    expect(financeOverview).toContain('accrued_gross_fee');
    expect(financeOverview).toContain('finalized_payable');
    expect(weeklyBillDialog).toContain('finalized');
    expect(restaurantSheet).toContain('admin-commercial-business');
    expect(restaurantSheet).toContain('Pricing Version');
    expect(financeSetup).toContain('Legacy weekly billing rules');
    expect(financePayments).toContain('Verify Payment');
  });

  it('keeps plans read-only and isolates BYOK controls from commercial billing panel', () => {
    expect(plans).toContain('Read-only');
    expect(plans).toContain('Disabled');
    expect(plans).not.toContain('EditPlanModal');
    expect(plans).not.toContain('ChangePlanModal');
    expect(restaurantSheet).not.toContain('Gemini API Key');
    expect(restaurantSheet).not.toContain('business_api');
    expect(platformSettings).toContain('Apply Global Model Change');
    expect(aiApi).not.toContain('updateManagedFee');
  });

  it('uses scoped query keys and structured financial mutations', () => {
    expect(financeOverview).toContain('finance-overview');
    expect(financeRestaurantBilling).toContain('admin-commercial-businesses');
    expect(financeOverview).not.toContain('window.prompt');
    expect(restaurantSheet).not.toContain('window.prompt');
  });

  it('uses the read-only SuperAdmin order detail contract and pricing metadata', () => {
    expect(commercialApi).toContain('/businesses/${businessId}/orders/${entryId}');
    expect(commercialApi).toContain('created_at: string | null');
    expect(commercialApi).toContain('OrderItemSnapshot');
    expect(restaurantSheet).toContain('admin-commercial-order');
  });
});
