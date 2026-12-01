import { describe, expect, it } from 'vitest';
import { effectiveUsageMode, monthProjection, paymentUrgency, timeAgo } from '../features/settings/components/BillingWhatsAppUsage';
import { commissionBasis } from '../lib/billingDisplay';

describe('Meta\'s own counts and the coverage shown', () => {
  const covered = { meta: { covered: true } };
  const notCovered = { meta: { covered: false } };

  it('an incomplete month reads as running (this month) or complete (earlier) only when Meta covers every number', () => {
    expect(effectiveUsageMode('incomplete', [covered], true)).toBe('provisional');
    expect(effectiveUsageMode('incomplete', [covered], false)).toBe('complete');
    expect(effectiveUsageMode('incomplete', [covered, notCovered], true)).toBe('incomplete');
    expect(effectiveUsageMode('incomplete', [{}], true)).toBe('incomplete');
    expect(effectiveUsageMode('incomplete', [], true)).toBe('incomplete');
  });

  it('never upgrades unavailable or not-yet-recorded states', () => {
    expect(effectiveUsageMode('unavailable', [covered], true)).toBe('unavailable');
    expect(effectiveUsageMode('none_recorded', [covered], true)).toBe('none_recorded');
  });

  it('says how long ago Meta was read', () => {
    const now = Date.parse('2026-12-10T12:00:00Z');
    expect(timeAgo('2026-12-10T11:59:40Z', now)).toBe('just now');
    expect(timeAgo('2026-12-10T11:40:00Z', now)).toBe('20 minutes ago');
    expect(timeAgo('2026-12-10T09:00:00Z', now)).toBe('3 hours ago');
    expect(timeAgo('2026-12-08T12:00:00Z', now)).toBe('2 days ago');
    expect(timeAgo(null, now)).toBeNull();
    expect(timeAgo('not a time', now)).toBeNull();
  });
});

const a = (limit: number, remaining: number) => ({ allowance_limit: limit, allowance_remaining: remaining });

describe('payment banner urgency follows the free messages left on the tightest number', () => {
  it('plenty left is calm, 20% or less is low, none left is out', () => {
    expect(paymentUrgency([a(1000, 990)])).toBe('calm');
    expect(paymentUrgency([a(1000, 201)])).toBe('calm');
    expect(paymentUrgency([a(1000, 200)])).toBe('low');
    expect(paymentUrgency([a(1000, 1)])).toBe('low');
    expect(paymentUrgency([a(1000, 0)])).toBe('out');
  });

  it('several numbers: the one with the fewest left decides; no figures means calm', () => {
    expect(paymentUrgency([a(1000, 900), a(1000, 50)])).toBe('low');
    expect(paymentUrgency([a(1000, 900), a(1000, 0)])).toBe('out');
    expect(paymentUrgency([])).toBe('calm');
    expect(paymentUrgency([a(0, 0)])).toBe('calm');   // no limit known: nothing to warn about
  });
});

describe('end-of-month projection', () => {
  const december = { start: '2026-12-01T00:00:00Z', end: '2027-01-01T00:00:00Z' };

  it('scales the month so far to the whole month', () => {
    // 10 days of 31 gone, 100 used: about 310 by the end of the month.
    expect(monthProjection(100, december, Date.parse('2026-12-11T00:00:00Z'))).toBe(310);
  });

  it('says nothing on the first day, before the month, or after it', () => {
    expect(monthProjection(5, december, Date.parse('2026-12-01T20:00:00Z'))).toBeNull();
    expect(monthProjection(5, december, Date.parse('2026-11-30T20:00:00Z'))).toBeNull();
    expect(monthProjection(5, december, Date.parse('2027-01-02T00:00:00Z'))).toBeNull();
  });
});

describe('commission basis follows the restaurant\'s discount basis', () => {
  const terms = (components: string[], discount_basis?: 'after_discount' | 'before_discount') => ({
    rate_basis_points: 500, minimum_fee_minor: null, maximum_fee_minor: 10_000, eligible_value_components: components,
    billable_sources: ['whatsapp_ai'], source: 'global', effective_from: null, effective_until: null, discount_basis,
  });

  it('before discounts is never described as after any discount', () => {
    expect(commissionBasis(terms(['items', 'delivery'], 'before_discount'))).toBe('on the value of the items and delivery before any discount');
    expect(commissionBasis(terms(['items'], 'before_discount'))).toBe('on the value of the menu items before any discount (delivery is not charged)');
  });

  it('after discounts, and an older response without the field, read "after any discount"', () => {
    expect(commissionBasis(terms(['items', 'delivery'], 'after_discount'))).toBe('on the value of the items and delivery after any discount');
    expect(commissionBasis(terms(['items', 'delivery']))).toBe('on the value of the items and delivery after any discount');
  });
});
