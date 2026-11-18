import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const router = readFileSync(new URL('../app/router.tsx', import.meta.url), 'utf8');
const sidebar = readFileSync(new URL('../features/superadmin/components/AdminSidebar.tsx', import.meta.url), 'utf8');
const financePage = readFileSync(new URL('../features/superadmin/pages/FinancePage.tsx', import.meta.url), 'utf8');

describe('Finance workspace foundation', () => {
  it('adds the Finance route while retaining commercial-billing compatibility redirect', () => {
    expect(router).toContain("path: 'finance'");
    expect(router).toContain("path: 'commercial-billing'");
    expect(router).toContain("CommercialBillingLegacyRedirect");
    expect(router).not.toContain("CommercialBillingPage");
    expect(router).toContain("path: 'ai-usage'");
  });

  it('keeps Finance in sidebar without legacy commercial-billing navigation item', () => {
    expect(sidebar).toContain("to: '/admin/finance', label: 'Finance'");
    expect(sidebar).not.toContain("to: '/admin/commercial-billing'");
    expect(sidebar).toContain('AI Monitoring');
  });

  it('has seven URL-controlled sections (including Wallet Top-ups and, since Phase 9, PAYG) with a safe overview fallback', () => {
    expect(financePage).toContain("['overview', 'restaurants', 'payments', 'wallet-topups', 'payg', 'costs', 'setup']");
    expect(financePage).toContain("'wallet-topups': 'Wallet Top-ups'");
    expect(financePage).toContain('<TabsContent value="wallet-topups"><FinanceWalletTopUps /></TabsContent>');
    expect(financePage).toContain('<TabsContent value="payg"><PaygControl /></TabsContent>');
    // The weekly Payments section is still its own, separate tab.
    expect(financePage).toContain('<TabsContent value="payments"><FinancePayments /></TabsContent>');
    expect(financePage).toContain(": 'overview'");
    expect(financePage).toContain('value={activeSection}');
    // Switching sections starts from the section alone; only a restaurant filter between claim queues is carried over.
    expect(financePage).toContain("new URLSearchParams({ section: to })");
    expect(financePage).toContain("restaurantScopedSections: readonly FinanceSection[] = ['payments', 'wallet-topups']");
    expect(financePage).toContain('setSearchParams(financeSectionParams(searchParams, activeSection, section as FinanceSection))');
  });
});
