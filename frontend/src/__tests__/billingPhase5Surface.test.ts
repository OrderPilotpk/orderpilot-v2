import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const settingsSource = readFileSync(
  new URL('../features/settings/SettingsPage.tsx', import.meta.url),
  'utf8',
);
const billingSource = readFileSync(
  new URL('../features/settings/components/BillingUsageSettings.tsx', import.meta.url),
  'utf8',
);
const apiSource = readFileSync(
  new URL('../features/settings/api/commercialBillingApi.ts', import.meta.url),
  'utf8',
);

describe('billing refactor phase 5 product surface', () => {
  it('exposes read-only Billing & Usage and removes the old restaurant billing surface', () => {
    expect(settingsSource).toContain('Billing &amp; Usage');
    expect(settingsSource).not.toContain('Subscription & Billing');
    expect(settingsSource).not.toContain('useSubscription');
    expect(settingsSource).not.toContain('UsageApiSettings');
    expect(settingsSource).toContain('billing_usage');
  });

  it('uses only commercial read APIs and does not expose technical AI fields', () => {
    expect(billingSource).toContain('getOverview');
    expect(billingSource).toContain('getOrders');
    expect(billingSource).toContain('getStatements');
    expect(billingSource).toContain('pricing_explanation');
    expect(billingSource).not.toMatch(/provider[_ ]cost|input[_ ]tokens|output[_ ]tokens|api[_ ]key|gemini/i);
    expect(billingSource).not.toContain('Math.random');
    expect(billingSource).not.toContain('mutation');
  });

  it('contains tenant-scoped read-only route clients only', () => {
    expect(apiSource).toContain("'/billing/overview'");
    expect(apiSource).toContain('/billing/orders');
    expect(apiSource).toContain('/billing/statements');
    expect(apiSource).not.toMatch(/post|put|patch|delete/i);
  });
});
