import { describe, expect, it } from 'vitest';
import { ownerLabel, termsSourceLabel, termsWindow } from '../features/superadmin/finance/payg/paygDisplay';
import type { CommissionTerms } from '../features/superadmin/api/prepaidAdminApi';

const terms = (over: Partial<CommissionTerms>): CommissionTerms => ({
  rate_basis_points: 500, minimum_fee_minor: null, maximum_fee_minor: 10000, eligible_value_components: ['items', 'delivery'],
  billable_sources: [], source: 'payg_override', effective_from: '2026-01-05T00:00:00Z', effective_until: null, ...over,
});

describe('SuperAdmin finance wording', () => {
  it('never claims verified direct Meta billing; owners are recorded, not verified', () => {
    const all = ['restaurant_direct', 'orderpilot', 'unknown'].map(ownerLabel).join(' | ');
    expect(all).not.toMatch(/verified/i);
    expect(ownerLabel('restaurant_direct')).toBe('Recorded as billed to the restaurant');
    expect(ownerLabel('something_new')).toBe('something_new');
  });

  it('names the pricing source and window from the server record', () => {
    expect(termsSourceLabel('payg_override')).toBe('Restaurant-specific terms');
    expect(termsSourceLabel('payg_global')).toBe('Platform PAYG terms');
    expect(termsSourceLabel('payg_trial')).toBe('Free trial terms');
    expect(termsSourceLabel(null)).toBe('Source not recorded');
    expect(termsWindow(terms({}))).toBe('from 2026-01-05, no end date');
    expect(termsWindow(terms({ effective_from: null, effective_until: '2026-03-01T00:00:00Z' }))).toBe('from the start until 2026-03-01');
  });
});
