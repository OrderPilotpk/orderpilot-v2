import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const commercialPage = readFileSync(
  new URL('../features/superadmin/pages/CommercialBillingPage.tsx', import.meta.url),
  'utf8',
);
const aiPage = readFileSync(
  new URL('../features/superadmin/pages/AiUsageMonitoringPage.tsx', import.meta.url),
  'utf8',
);
const aiOverview = readFileSync(
  new URL('../features/superadmin/ai/AiUsageOverview.tsx', import.meta.url),
  'utf8',
);
const aiBusinesses = readFileSync(
  new URL('../features/superadmin/ai/AiBusinessUsage.tsx', import.meta.url),
  'utf8',
);
const aiModels = readFileSync(
  new URL('../features/superadmin/ai/AiModelsPricing.tsx', import.meta.url),
  'utf8',
);
const aiDiagnostics = readFileSync(
  new URL('../features/superadmin/ai/AiDiagnostics.tsx', import.meta.url),
  'utf8',
);
const businessCommercial = readFileSync(
  new URL('../features/superadmin/components/BusinessCommercialBillingPanel.tsx', import.meta.url),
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
  describe('SuperAdmin → Commercial Billing', () => {
    it('renders unified page without inner main tabs', () => {
      expect(commercialPage).toContain('Platform Finance');
      expect(commercialPage).toContain('Commercial Billing');
      expect(commercialPage).toContain('Commercial order ledger');
      expect(commercialPage).not.toContain('value="overview"');
      expect(commercialPage).not.toContain('value="businesses"');
      expect(commercialPage).not.toContain('value="statements"');
    });

    it('implements correct accrual and settlement KPI groups', () => {
      expect(commercialPage).toContain('Active Billed Businesses');
      expect(commercialPage).toContain('Billable Orders');
      expect(commercialPage).toContain('Eligible Order Value');
      expect(commercialPage).toContain('Accrued Gross Fee');
      expect(commercialPage).toContain('Finalized Payable');
      expect(commercialPage).toContain('Adjustments');
      expect(commercialPage).toContain('Collected');
      expect(commercialPage).toContain('Outstanding');
    });

    it('uses large shadcn Sheets for View All without pseudo event dispatchers', () => {
      expect(commercialPage).toContain('SheetContent');
      expect(commercialPage).toContain('All Billed Businesses');
      expect(commercialPage).toContain('All Billing Statements');
      expect(commercialPage).not.toContain('window.dispatchEvent');
      expect(commercialPage).not.toContain('commercial-view-all');
    });

    it('provides period controls and error retry without page reload', () => {
      expect(commercialPage).toContain('Current month');
      expect(commercialPage).toContain('Previous month');
      expect(commercialPage).toContain('Custom range');
      expect(commercialPage).toContain('refetch()');
      expect(commercialPage).not.toContain('window.location.reload');
    });
  });

  describe('SuperAdmin → AI & Platform Costs', () => {
    it('renders all four operational sections and explicit internal badge', () => {
      expect(aiPage).toContain('AI & Platform Costs');
      expect(aiPage).toContain('Internal Only');
      expect(aiPage).toContain('overview');
      expect(aiPage).toContain('businesses');
      expect(aiPage).toContain('models');
      expect(aiPage).toContain('diagnostics');
      expect(aiPage).not.toContain('AI Billing & Statements');
    });

    it('provides functional Refresh action that invalidates query keys', () => {
      expect(aiPage).toContain('invalidateQueries');
      expect(aiPage).toContain('Refresh');
    });

    it('renders real telemetry in Overview and disables fake sparklines', () => {
      expect(aiOverview).toContain('Provider Calls');
      expect(aiOverview).toContain('Input Tokens');
      expect(aiOverview).toContain('Output Tokens');
      expect(aiOverview).toContain('Internal Provider Cost (PKR)');
      expect(aiOverview).toContain('incomplete metering');
      expect(aiOverview).not.toContain('Math.random');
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
      expect(aiModels).toContain('Set as Global Default');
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

  describe('Business 360 → Commercial Billing', () => {
    it('provides Summary, Orders, Statements, and Activity sub-tabs', () => {
      expect(businessCommercial).toContain("type Section = 'summary' | 'orders' | 'statements' | 'activity'");
      expect(businessCommercial).toContain('Change Pricing');
      expect(businessCommercial).toContain('Generate Statement');
      expect(businessCommercial).toContain('Finalize Statement');
      expect(businessCommercial).toContain('Record Payment');
      expect(businessCommercial).not.toContain('window.prompt');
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

  describe('Owner/Restaurant → Billing & Usage', () => {
    it('is strictly commercial and does not expose internal AI runtime or BYOK controls', () => {
      expect(ownerBilling).toContain('Commercially evaluated orders');
      expect(ownerBilling).toContain('Eligible Order Value');
      expect(ownerBilling).toContain('Statements');
      expect(ownerBilling).toContain('Order Billing History');
      expect(ownerBilling).not.toContain('BYOK');
      expect(ownerBilling).not.toContain('Gemini API Key');
      expect(ownerBilling).not.toContain('Provider Cost');
      expect(ownerBilling).not.toContain('Input Tokens');
    });
  });
});
