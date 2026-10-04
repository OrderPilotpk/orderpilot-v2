import { describe, expect, it } from 'vitest';
import { buildCommercialBillingRedirectTarget } from '../features/superadmin/pages/CommercialBillingLegacyRedirect';

describe('Commercial Billing legacy compatibility redirect', () => {
  it('A: redirects base /admin/commercial-billing without params to Finance Overview', () => {
    expect(buildCommercialBillingRedirectTarget('')).toBe('/admin/finance?section=overview');
    expect(buildCommercialBillingRedirectTarget('?')).toBe('/admin/finance?section=overview');
  });

  it('B: preserves period=previous parameter', () => {
    expect(buildCommercialBillingRedirectTarget('?period=previous')).toBe(
      '/admin/finance?section=overview&period=previous'
    );
  });

  it('C: preserves period=current parameter', () => {
    expect(buildCommercialBillingRedirectTarget('?period=current')).toBe(
      '/admin/finance?section=overview&period=current'
    );
  });

  it('D: preserves valid custom period range with start < end', () => {
    expect(
      buildCommercialBillingRedirectTarget('?period=custom&start=2026-09-01&end=2026-09-30')
    ).toBe('/admin/finance?section=overview&period=custom&start=2026-09-01&end=2026-09-30');
  });

  it('E: falls back safely when custom period is missing start or end date', () => {
    expect(buildCommercialBillingRedirectTarget('?period=custom')).toBe(
      '/admin/finance?section=overview'
    );
    expect(buildCommercialBillingRedirectTarget('?period=custom&start=2026-09-01')).toBe(
      '/admin/finance?section=overview'
    );
    expect(buildCommercialBillingRedirectTarget('?period=custom&end=2026-09-30')).toBe(
      '/admin/finance?section=overview'
    );
  });

  it('F: falls back safely when custom period dates are malformed or invalid calendar dates', () => {
    expect(
      buildCommercialBillingRedirectTarget('?period=custom&start=not-a-date&end=2026-09-30')
    ).toBe('/admin/finance?section=overview');
    expect(
      buildCommercialBillingRedirectTarget('?period=custom&start=2026-02-31&end=2026-03-15')
    ).toBe('/admin/finance?section=overview');
  });

  it('G: falls back safely when custom period start date is greater than or equal to end date', () => {
    expect(
      buildCommercialBillingRedirectTarget('?period=custom&start=2026-09-30&end=2026-09-01')
    ).toBe('/admin/finance?section=overview');
    expect(
      buildCommercialBillingRedirectTarget('?period=custom&start=2026-09-15&end=2026-09-15')
    ).toBe('/admin/finance?section=overview');
  });

  it('H: falls back safely when period is unknown or unsupported', () => {
    expect(buildCommercialBillingRedirectTarget('?period=unknown')).toBe(
      '/admin/finance?section=overview'
    );
    expect(buildCommercialBillingRedirectTarget('?period=all_time')).toBe(
      '/admin/finance?section=overview'
    );
    expect(buildCommercialBillingRedirectTarget('?period=quarterly')).toBe(
      '/admin/finance?section=overview'
    );
  });

  it('I: strips unrelated legacy query params and does not blindly forward them', () => {
    expect(
      buildCommercialBillingRedirectTarget('?period=current&tab=statements&page=2&filter=active')
    ).toBe('/admin/finance?section=overview&period=current');
    expect(
      buildCommercialBillingRedirectTarget('?tab=businesses&status=active&search=biryani')
    ).toBe('/admin/finance?section=overview');
  });
});
