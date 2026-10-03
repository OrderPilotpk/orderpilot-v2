import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const sidebar = readFileSync(new URL('../features/superadmin/components/AdminSidebar.tsx', import.meta.url), 'utf8');
const router = readFileSync(new URL('../app/router.tsx', import.meta.url), 'utf8');
const commercialPage = readFileSync(new URL('../features/superadmin/pages/CommercialBillingPage.tsx', import.meta.url), 'utf8');
const businessPanel = readFileSync(new URL('../features/superadmin/components/BusinessCommercialBillingPanel.tsx', import.meta.url), 'utf8');
const aiPage = readFileSync(new URL('../features/superadmin/pages/AiUsageMonitoringPage.tsx', import.meta.url), 'utf8');
const plans = readFileSync(new URL('../features/superadmin/pages/PlansBillingPage.tsx', import.meta.url), 'utf8');
const aiModels = readFileSync(new URL('../features/superadmin/ai/AiModelCatalogPanel.tsx', import.meta.url), 'utf8');
const aiApi = readFileSync(new URL('../features/superadmin/ai/api/adminAiApi.ts', import.meta.url), 'utf8');
const commercialApi = readFileSync(new URL('../features/superadmin/api/commercialBillingAdminApi.ts', import.meta.url), 'utf8');
const platformSettings = readFileSync(new URL('../features/superadmin/pages/PlatformSettingsPage.tsx', import.meta.url), 'utf8');

describe('billing refactor phase 6 product surface', () => {
  it('separates Commercial Billing from AI Monitoring in navigation and routing', () => {
    expect(sidebar).toContain('Commercial Billing');
    expect(sidebar).toContain('AI Monitoring');
    expect(router).toContain("path: 'commercial-billing'");
    expect(aiPage).toContain('AI Monitoring');
  });

  it('renders real commercial KPI and Business 360 accounting concepts', () => {
    expect(commercialPage).toContain('active_billed_businesses');
    expect(commercialPage).toContain('Accrued Gross Fee');
    expect(commercialPage).toContain('Outstanding');
    expect(businessPanel).toContain("type Section = 'summary' | 'orders' | 'statements' | 'activity'");
    expect(businessPanel).toContain('Pricing Version History');
    expect(businessPanel).toContain('Commercial Audit Trail');
    expect(businessPanel).toContain('Finalize Statement');
  });

  it('keeps plans read-only and isolates BYOK controls from commercial billing panel', () => {
    expect(plans).toContain('Read-only');
    expect(plans).toContain('Disabled');
    expect(plans).not.toContain('EditPlanModal');
    expect(plans).not.toContain('ChangePlanModal');
    expect(businessPanel).not.toContain('Gemini API Key');
    expect(businessPanel).not.toContain('business_api');
    expect(platformSettings).toContain('Apply Global Model Change');
    expect(aiApi).not.toContain('updateManagedFee');
  });

  it('uses scoped query keys and structured financial mutations', () => {
    expect(businessPanel).toContain("'admin-commercial-orders'");
    expect(businessPanel).toContain('Generate Statement');
    expect(businessPanel).toContain('Record Payment');
    expect(businessPanel).not.toContain('window.prompt');
  });

  it('uses the read-only SuperAdmin order detail contract and pricing metadata', () => {
    expect(commercialApi).toContain('/businesses/${businessId}/orders/${entryId}');
    expect(commercialApi).toContain('created_at: string | null');
    expect(commercialApi).toContain('OrderItemSnapshot');
    expect(businessPanel).toContain('admin-commercial-order');
  });
});
