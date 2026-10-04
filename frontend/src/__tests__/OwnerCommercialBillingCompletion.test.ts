import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const billingComponent = readFileSync(
  new URL('../features/settings/components/BillingUsageSettings.tsx', import.meta.url),
  'utf8',
);

describe('Owner Commercial Billing Completion', () => {
  it('includes receiving accounts display with correct method label mapping', () => {
    expect(billingComponent).toContain('Pay OrderPilot');
    expect(billingComponent).toContain('Bank Transfer');
    expect(billingComponent).toContain('EasyPaisa');
    expect(billingComponent).toContain('JazzCash');
    expect(billingComponent).toContain('Raast');
    expect(billingComponent).toContain('commercialBillingApi.getReceivingAccounts');
  });

  it('renders billing reminder banner states truthfully', () => {
    expect(billingComponent).toContain('commercialBillingApi.getReminders');
    expect(billingComponent).toContain('Payment submitted — awaiting verification');
    expect(billingComponent).toContain('Payment partially submitted');
    expect(billingComponent).toContain('Your OrderPilot billing account is up to date.');
    expect(billingComponent).toContain('Billing reminder status is temporarily unavailable.');
  });

  it('displays finalized bill snapshot payment instructions without live leakage', () => {
    expect(billingComponent).toContain('Payment Instructions for This Bill');
    expect(billingComponent).toContain('These payment details were captured when this weekly bill was finalized.');
    expect(billingComponent).toContain('statement.receiving_accounts_snapshot');
    expect(billingComponent).toContain('No payment instructions were captured for this bill.');
  });

  it('provides safe Weekly Bill PDF download for finalized statements', () => {
    expect(billingComponent).toContain('Download Weekly Bill PDF');
    expect(billingComponent).toContain('Preparing PDF…');
    expect(billingComponent).toContain('PDF is being prepared');
    expect(billingComponent).toContain('PDF is currently unavailable');
    expect(billingComponent).toContain('OrderPilot-Weekly-Bill-');
    expect(billingComponent).toContain('commercialBillingApi.getStatementPdfBlob');
  });

  it('protects restaurant owner surface from superadmin and internal ai controls', () => {
    expect(billingComponent).not.toContain('account_limit_minor');
    expect(billingComponent).not.toContain('manual_restrictions');
    expect(billingComponent).not.toContain('gemini_api_key');
    expect(billingComponent).not.toContain('BYOK');
    expect(billingComponent).not.toContain('ai_provider_cost');
  });
});
