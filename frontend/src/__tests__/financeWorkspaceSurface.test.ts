import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const router = readFileSync(new URL('../app/router.tsx', import.meta.url), 'utf8');
const sidebar = readFileSync(new URL('../features/superadmin/components/AdminSidebar.tsx', import.meta.url), 'utf8');
const financePage = readFileSync(new URL('../features/superadmin/pages/FinancePage.tsx', import.meta.url), 'utf8');

describe('Finance workspace foundation', () => {
  it('adds the Finance route without removing existing financial routes', () => {
    expect(router).toContain("path: 'finance'");
    expect(router).toContain("path: 'commercial-billing'");
    expect(router).toContain("path: 'ai-usage'");
  });

  it('places Finance before the existing financial navigation items', () => {
    expect(sidebar).toContain("to: '/admin/finance', label: 'Finance'");
    expect(sidebar.indexOf("to: '/admin/finance'")).toBeLessThan(sidebar.indexOf("to: '/admin/commercial-billing'"));
    expect(sidebar).toContain('AI & Platform Costs');
  });

  it('has five URL-controlled sections with a safe overview fallback', () => {
    expect(financePage).toContain("['overview', 'restaurants', 'payments', 'costs', 'setup']");
    expect(financePage).toContain(": 'overview'");
    expect(financePage).toContain('value={activeSection}');
    expect(financePage).toContain('setSearchParams({ section })');
  });
});
