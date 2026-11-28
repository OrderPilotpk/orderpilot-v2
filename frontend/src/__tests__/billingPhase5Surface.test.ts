import { describe, expect, it } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';

const read = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');
const settingsSource = read('../features/settings/SettingsPage.tsx');
const apiSource = read('../features/settings/api/commercialBillingApi.ts');
const switchSource = read('../features/settings/components/BillingModeSwitch.tsx');
const dashboardSource = read('../features/dashboard/RestaurantDashboard.tsx');

describe('billing refactor phase 5 product surface', () => {
  it('exposes OrderPilot Billing and removes the old restaurant billing surface', () => {
    expect(settingsSource).toContain('OrderPilot billing');
    expect(settingsSource).not.toContain('Subscription & Billing');
    expect(settingsSource).not.toContain('useSubscription');
    expect(settingsSource).not.toContain('UsageApiSettings');
    expect(settingsSource).toContain('billing_usage');
  });

  it('keeps the receiving-account contract the wallet Add Money flow needs', () => {
    expect(apiSource).toContain('/billing/receiving-accounts');
    expect(apiSource).toContain("export type CommercialReceivingAccountSnapshot = Omit<CommercialReceivingAccount, 'id'>");
    expect(apiSource).toContain('export function decimalToMinor');
  });
});

describe('weekly billing is retired from the restaurant frontend', () => {
  it('has no weekly billing screen, and the billing switch only ever offers the wallet', () => {
    expect(existsSync(new URL('../features/settings/components/BillingUsageSettings.tsx', import.meta.url))).toBe(false);
    expect(switchSource).not.toContain('BillingUsageSettings');
    expect(switchSource).toContain('<WalletBillingSettings />');
    expect(switchSource).toContain('weekly-billing-retired');
  });

  it('no longer calls the weekly statement, payment or reminder endpoints', () => {
    expect(apiSource).not.toContain('/billing/statements');
    expect(apiSource).not.toContain('/billing/payments');
    expect(apiSource).not.toContain('/billing/reminders');
    expect(apiSource).not.toMatch(/getStatements?\b|getPayments?\b|submitPayment|uploadPaymentProof|getPaymentProofBlob|getReminders/);
  });

  it('shows no weekly-bill reminder banner on the dashboard', () => {
    expect(dashboardSource).not.toContain('getReminders');
    expect(dashboardSource).not.toContain('dashboard-billing-alert');
    expect(dashboardSource).not.toContain('commercial-billing-reminders');
  });
});
