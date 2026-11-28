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

  it('has seven single-level destinations, with a safe overview fallback and redirects for old links', () => {
    expect(financePage).toContain('<FinanceNav active={section} />');
    expect(financePage).toContain('resolveFinanceRedirect(searchParams)');
    expect(financePage).toContain("section === 'wallets' && <FinanceWalletTopUps />");
    // Weekly billing is retired: no legacy destination, component or import remains on the page.
    expect(financePage).not.toMatch(/legacy/i);
    expect(financePage).not.toContain('FinanceLegacy');
    expect(financePage).toContain("section === 'whatsapp' && <FinanceWhatsApp />");
    expect(financePage).toContain(": 'overview'");
    // No tab bar and no nested PAYG control any more.
    expect(financePage).not.toContain('TabsList');
    expect(financePage).not.toContain('PaygControl');
  });
});
