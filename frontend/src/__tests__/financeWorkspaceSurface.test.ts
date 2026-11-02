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

  it('has five URL-controlled sections with safe overview fallback and monthly deep-link redirect', () => {
    expect(financePage).toContain("['overview', 'restaurants', 'payments', 'costs', 'setup']");
    expect(financePage).toContain("searchParams.get('section') === 'monthly'");
    expect(financePage).toContain(": 'overview'");
    expect(financePage).toContain('value={activeSection}');
    expect(financePage).toContain('setSearchParams(next)');
  });
});
