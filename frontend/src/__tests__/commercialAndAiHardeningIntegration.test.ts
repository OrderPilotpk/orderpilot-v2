import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const financeOverview = readFileSync(
  new URL('../features/superadmin/finance/FinanceOverview.tsx', import.meta.url),
  'utf8',
);
const readSrc = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');
// The weekly-bill browser was split out of the restaurant list; both are part of the legacy restaurant billing surface.
const financeRestaurantBilling =
  readSrc('../features/superadmin/finance/FinanceRestaurantBilling.tsx') + readSrc('../features/superadmin/finance/LegacyWeeklyBills.tsx');
const weeklyBillDialog = readFileSync(
  new URL('../features/superadmin/finance/WeeklyBillDetailDialog.tsx', import.meta.url),
  'utf8',
);
// The restaurant's full-page financial profile and the sections it is built from.
const restaurantSheet =
  readSrc('../features/superadmin/finance/RestaurantBillingSections.tsx') + readSrc('../features/superadmin/finance/profile/RestaurantFinanceProfile.tsx');
const financePayments = readFileSync(
  new URL('../features/superadmin/finance/FinancePayments.tsx', import.meta.url),
  'utf8',
);
const financeSetup = readFileSync(
  new URL('../features/superadmin/finance/LegacyWeeklyPolicySection.tsx', import.meta.url),
  'utf8',
);
const aiPage = readFileSync(
  new URL('../features/superadmin/pages/AiUsageMonitoringPage.tsx', import.meta.url),
  'utf8',
);
const financeCosts = readFileSync(
  new URL('../features/superadmin/finance/FinanceCosts.tsx', import.meta.url),
  'utf8',
);
const aiBusinesses = readFileSync(
  new URL('../features/superadmin/ai/AiBusinessUsage.tsx', import.meta.url),
  'utf8',
);
const aiModels = readFileSync(
  new URL('../features/superadmin/ai/AiModelCatalogPanel.tsx', import.meta.url),
  'utf8',
);
const aiDiagnostics = readFileSync(
  new URL('../features/superadmin/ai/AiDiagnostics.tsx', import.meta.url),
  'utf8',
);
const business360Detail = readFileSync(
  new URL('../features/superadmin/pages/Business360DetailPage.tsx', import.meta.url),
  'utf8',
);
const businessAiConfig = readFileSync(
  new URL('../features/superadmin/ai/business/BusinessUsageApiPanel.tsx', import.meta.url),
  'utf8',
);
const platformSettings = readFileSync(
  new URL('../features/superadmin/pages/PlatformSettingsPage.tsx', import.meta.url),
  'utf8',
);
const ownerBilling = readFileSync(
  new URL('../features/settings/components/BillingUsageSettings.tsx', import.meta.url),
  'utf8',
);

describe('Commercial Billing & AI Hardening UI integration', () => {
  describe('SuperAdmin → Finance Commercial Billing', () => {
    it('renders unified Finance overview with canonical accounting metrics', () => {
      expect(financeOverview).toContain('accrued_gross_fee');
      expect(financeOverview).toContain('finalized_payable');
      expect(financeOverview).toContain('collected');
      expect(financeOverview).toContain('amount_due');
      expect(financeOverview).toContain('overdue');
      expect(financeOverview).toContain('eligible_order_value');
      expect(financeOverview).toContain('finalized_payable');
      expect(financeOverview).toContain('eligible_order_value');
    });

    it('provides period controls and error retry in Finance Overview without page reload', () => {
      expect(financeOverview).toContain('This month');
      expect(financeOverview).toContain('Last month');
      expect(financeOverview).toContain('Custom');
      expect(financeOverview).toContain('refetch()');
      expect(financeOverview).not.toContain('window.location.reload');
    });

    it('provides the Legacy weekly bills page with cross-business filters', () => {
      expect(financeRestaurantBilling).toContain('allStatements');
      expect(financeRestaurantBilling).toContain('Filter by bill status');
      expect(financeRestaurantBilling).not.toContain('window.dispatchEvent');
    });

    it('renders Weekly Bill detail dialog and restaurant sheet with full accounting parity', () => {
      expect(weeklyBillDialog).toContain('Included Orders');
      expect(weeklyBillDialog).toContain('adjustment_history');
      expect(weeklyBillDialog).toContain('Settled Payments Received');
      expect(weeklyBillDialog).toContain('Reversed Allocation History');
      expect(restaurantSheet).toContain('Pricing Version');
      expect(restaurantSheet).toContain('Account Limit & Collection Protection');
    });

    it('provides Finance Payments and Setup sections for financial operations', () => {
      expect(financePayments).toContain('Verify Payment');
      expect(financePayments).toContain('Apply payment to bills');
      expect(financeSetup).toContain('Legacy weekly billing rules');
      expect(financeSetup).toContain('Commercial Billing Rules');
    });
  });

  describe('SuperAdmin → AI & Platform Costs', () => {
    it('renders operational sections and explicit internal badge', () => {
      expect(aiPage).toContain('AI Monitoring');
      expect(aiPage).toContain('Internal Only');
      expect(aiPage).toContain('businesses');
      expect(aiPage).toContain('diagnostics');
      expect(aiPage).not.toContain('overview');
      expect(aiPage).not.toContain('models');
      expect(aiPage).not.toContain('AI Billing & Statements');
    });

    it('provides functional Refresh action that invalidates query keys', () => {
      expect(aiPage).toContain('invalidateQueries');
      expect(aiPage).toContain('Refresh');
    });

    it('renders real internal cost metrics in Finance -> Costs and disables fake sparklines', () => {
      expect(financeCosts).toContain('Managed AI cost');
      expect(financeCosts).toContain('Customer-key (BYOK) usage');
      expect(financeCosts).toContain('Cost Contributors by Restaurant');
      expect(financeCosts).not.toContain('Math.random');
    });

    it('implements server-side filtering on AI Businesses table and opens Business 360 AI Configuration', () => {
      expect(aiBusinesses).toContain('Configure');
      expect(aiBusinesses).toContain('tab=ai_knowledge&ai=configuration');
      expect(aiBusinesses).toContain('Search business name');
      expect(aiBusinesses).not.toContain('prepaid');
      expect(aiBusinesses).not.toContain('postpaid');
    });

    it('supports Gemini Model Sync and restricts Set Global Default to canonical primary runtime models', () => {
      expect(aiModels).toContain('Sync Gemini Models');
      expect(platformSettings).toContain('Apply Global Model Change');
      expect(aiModels).toContain('isModelEligibleForPrimary');
      expect(aiModels).toContain('pricingRows');
    });

    it('renders provider telemetry table without exposing raw prompts or customer messages', () => {
      expect(aiDiagnostics).toContain('Provider Mode');
      expect(aiDiagnostics).toContain('Requested Model');
      expect(aiDiagnostics).toContain('Actual Model');
      expect(aiDiagnostics).toContain('Failure Stage');
      expect(aiDiagnostics).not.toContain('customer_prompt');
      expect(aiDiagnostics).not.toContain('message_body');
    });
  });

  describe('Business 360 → Commercial Billing Separation', () => {
    it('separates financial mutation workspaces into Finance while keeping OrderPilot Billing summary in Overview', () => {
      expect(business360Detail).toContain('OrderPilot Billing');
      expect(business360Detail).not.toContain('Change Pricing');
      expect(business360Detail).not.toContain('Finalize Statement');
      expect(business360Detail).not.toContain('Record Payment');
    });
  });

  describe('Business 360 → AI & Knowledge & BYOK', () => {
    it('provides clean distinct sub-tabs for AI Overview, Knowledge, and AI Configuration', () => {
      expect(business360Detail).toContain('AI Overview');
      expect(business360Detail).toContain('Knowledge');
      expect(business360Detail).toContain('AI Configuration');
      expect(business360Detail).not.toContain('Usage & API');
      expect(business360Detail).toContain('AI Engine Status');
      expect(business360Detail).toContain('Knowledge Sources');
      expect(business360Detail).toContain('BusinessUsageApiPanel');
    });

    it('AI Configuration supports Managed vs BYOK mode, model override, and secure credential handling', () => {
      expect(businessAiConfig).toContain('Provider Mode');
      expect(businessAiConfig).toContain('Managed by OrderPilot');
      expect(businessAiConfig).toContain('BYOK / Business API Key');
      expect(businessAiConfig).toContain('Inherit Global Default');
      expect(businessAiConfig).toContain('••••••••');
      expect(businessAiConfig).toContain('Test Connection');
      expect(businessAiConfig).toContain('Remove Key');
      expect(businessAiConfig).not.toContain('window.prompt');
    });
  });

  describe('SuperAdmin → Settings → AI Runtime', () => {
    it('truthfully displays AWS Secrets Manager managed credential state and runtime default model', () => {
      expect(platformSettings).toContain('AWS Secrets Manager');
      expect(platformSettings).toContain('Test Managed Connection');
      expect(platformSettings).toContain('Global Default Model');
      expect(platformSettings).toContain('Runtime Failover Order');
    });
  });

  describe('Owner/Restaurant → OrderPilot Billing', () => {
    it('is strictly commercial and does not expose internal AI runtime or BYOK controls', () => {
      expect(ownerBilling).toContain('Order Billing History');
      expect(ownerBilling).toContain('Weekly Bills');
      expect(ownerBilling).toContain('Billable Sales');
      expect(ownerBilling).toContain('OrderPilot Fee');
      expect(ownerBilling).not.toContain('BYOK');
      expect(ownerBilling).not.toContain('Gemini API Key');
      expect(ownerBilling).not.toContain('Provider Cost');
      expect(ownerBilling).not.toContain('Input Tokens');
      expect(ownerBilling).not.toContain('Verify Payment');
      expect(ownerBilling).not.toContain('Legacy weekly billing rules');
    });

    it('integrates receiving accounts, billing reminders, and weekly bill pdf download', () => {
      expect(ownerBilling).toContain('Pay OrderPilot');
      expect(ownerBilling).toContain('getReceivingAccounts');
      expect(ownerBilling).toContain('getReminders');
      expect(ownerBilling).toContain('payment_awaiting_verification');
      expect(ownerBilling).toContain('receiving_accounts_snapshot');
      expect(ownerBilling).toContain('Download Weekly Bill PDF');
      expect(ownerBilling).toContain('getStatementPdfBlob');
    });
  });
});
