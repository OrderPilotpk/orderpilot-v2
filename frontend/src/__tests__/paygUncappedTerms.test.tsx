// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from '../api/http';
import { PaygPricingSection } from '../features/superadmin/finance/PaygPricingSection';
import { commercialBillingAdminApi, type PaygPricingView, type PaygTerms } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

/** Phase 3 terms: 5% of the discounted items, no per-order maximum. */
const uncapped: PaygTerms = {
  id: null, version: 0, source: 'built_in_default', commission_basis_points: 500, commission_percent: '5',
  max_fee_minor: null, eligible_value_components: ['items'], minimum_topup_minor: 50000, effective_from: null,
};

function view(current: PaygTerms): PaygPricingView {
  return {
    prepaid_billing_enabled: true,
    commission_v2_enabled: true,
    current,
    scheduled: null,
    defaults: current,
    history: [{ ...current, status: 'current', reason: 'Approved launch defaults', created_by_id: null, created_at: null }],
    fixed_rules: { billable_sources: ['whatsapp_ai'], trial_commission_basis_points: 0, charge_trigger: 'completed' },
    limits: { commission_basis_points: [0, 10000], max_fee_minor: [1, 10000000], minimum_topup_minor: [100, 10000000], max_days_ahead: 366 },
  };
}

function renderSection() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <PaygPricingSection />
    </QueryClientProvider>,
  );
}

describe('PAYG terms without a per-order maximum', () => {
  beforeEach(() => vi.restoreAllMocks());
  afterEach(() => cleanup());

  it('says there is no maximum and what the commission is charged on, instead of showing a false amount', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view(uncapped));
    renderSection();

    expect(await screen.findByTestId('payg-current-cap')).toHaveProperty('textContent', 'No maximum');
    expect(screen.getByTestId('payg-current-commission').textContent).toBe('5%');
    expect(screen.getByTestId('payg-current-basis').textContent).toContain('delivery is not charged');
    expect(screen.queryByText('PKR 0')).toBeNull();
  });

  it('keeps "no maximum" when only another value changes (sends null, not 0)', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view(uncapped));
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockResolvedValue(view(uncapped));
    renderSection();
    await screen.findByTestId('payg-current-cap');

    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '4' } });
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'Pilot rate' } });
    fireEvent.click(screen.getByText('Save as a new version'));

    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][0]).toMatchObject({ commission_basis_points: 400, max_fee_minor: null, minimum_topup_minor: 50000 });
  });

  it('asks for an explicit confirmation when a change would move existing restaurants, and sends the exact number', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view(uncapped));
    const impact = {
      restaurants_on_global_terms: 3, basis_change: 2, cap_removed: 2, affected_restaurants: 2, requires_confirmation: true,
      new_max_fee_minor: null, new_eligible_value_components: ['items'],
    };
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing')
      .mockRejectedValueOnce(new ApiError('This change would move 2 existing restaurant(s) at their next order.', 409, 'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED', { impact }))
      .mockResolvedValueOnce(view(uncapped));
    renderSection();
    await screen.findByTestId('payg-current-cap');

    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '4.5' } });
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'Launch terms' } });
    fireEvent.click(screen.getByText('Save as a new version'));

    const panel = await screen.findByTestId('payg-impact');
    expect(panel.textContent).toContain('2 restaurant(s) would move');
    expect(panel.textContent).toContain('items only, delivery not charged');
    expect(panel.textContent).toContain('no per-order maximum');
    expect(panel.textContent).toMatch(/per-order maximum\. Orders already placed keep their price\./);
    expect(update.mock.calls[0][0]).not.toHaveProperty('confirmed_affected_restaurants');

    fireEvent.click(screen.getByTestId('payg-impact-confirm'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(2));
    expect(update.mock.calls[1][0]).toMatchObject({ commission_basis_points: 450, confirmed_affected_restaurants: 2 });
    await waitFor(() => expect(screen.queryByTestId('payg-impact')).toBeNull());
  });

  it('still shows the launch terms basis and cap for a capped price', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view({ ...uncapped, commission_basis_points: 300, commission_percent: '3', max_fee_minor: 7500, eligible_value_components: ['items', 'delivery'] }));
    renderSection();

    expect(await screen.findByTestId('payg-current-cap')).toHaveProperty('textContent', 'PKR 75');
    expect(screen.getByTestId('payg-current-basis').textContent).toContain('items and delivery');
  });
});
