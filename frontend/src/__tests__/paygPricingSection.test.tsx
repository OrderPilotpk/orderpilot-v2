// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { PaygPricingSection } from '../features/superadmin/finance/PaygPricingSection';
import { ApiError } from '../api/http';
import { commercialBillingAdminApi, type PaygPricingView } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const defaults = { id: null, version: 0, source: 'built_in_default' as const, commission_basis_points: 300, commission_percent: '3', max_fee_minor: 7500, minimum_topup_minor: 50000, effective_from: null };

function view(overrides: Partial<PaygPricingView> = {}): PaygPricingView {
  return {
    prepaid_billing_enabled: false,
    current: defaults,
    scheduled: null,
    defaults,
    history: [{ ...defaults, status: 'current', reason: 'Approved launch defaults', created_by_id: null, created_at: null }],
    fixed_rules: { billable_sources: ['whatsapp_ai'], trial_commission_basis_points: 0, charge_trigger: 'completed' },
    limits: { commission_basis_points: [0, 10000], max_fee_minor: [1, 10000000], minimum_topup_minor: [100, 10000000], max_days_ahead: 366 },
    ...overrides,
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

describe('PaygPricingSection', () => {
  beforeEach(() => vi.restoreAllMocks());
  afterEach(() => cleanup());

  it('shows the current terms, that prepaid billing is off, and the history', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    renderSection();

    expect(await screen.findByTestId('payg-current-commission')).toHaveProperty('textContent', '3%');
    expect(screen.getByTestId('payg-current-cap').textContent).toBe('PKR 75');
    expect(screen.getByTestId('payg-current-minimum').textContent).toBe('PKR 500');
    expect(screen.getByText('Prepaid billing is OFF')).toBeTruthy();
    expect(screen.getAllByTestId('payg-history-row')).toHaveLength(1);
    expect(screen.getByText(/charged only on the channels switched on above/)).toBeTruthy();
  });

  it('shows a scheduled change', async () => {
    const scheduled = { ...defaults, id: 'v1', version: 1, source: 'superadmin' as const, commission_basis_points: 500, commission_percent: '5', effective_from: '2026-12-10T00:00:00+00:00', status: 'scheduled' as const, reason: 'From the 10th', created_by_id: 'u1', created_at: '2026-12-01T00:00:00+00:00' };
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view({ scheduled, history: [scheduled, { ...defaults, status: 'current', reason: 'Approved launch defaults', created_by_id: null, created_at: null }] }));
    renderSection();

    expect((await screen.findByTestId('payg-scheduled')).textContent).toContain('5%');
    expect(screen.getAllByTestId('payg-history-row')).toHaveLength(2);
  });

  it('needs a real change and a reason, and rejects values outside the rules', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    renderSection();
    const save = (await screen.findByText('Save as a new version')).closest('button') as HTMLButtonElement;

    expect(save.disabled).toBe(true); // nothing changed yet
    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '4' } });
    expect(save.disabled).toBe(true); // no reason yet
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'ab' } });
    expect(save.disabled).toBe(true); // reason too short
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'Raise to 4 percent' } });
    expect(save.disabled).toBe(false);

    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '101' } });
    expect(save.disabled).toBe(true);
    expect(screen.getByRole('alert').textContent).toContain('Commission must be a percentage');
    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '3' } }); // same as now
    expect(save.disabled).toBe(true);
  });

  it('sends the proposed terms in basis points and paisa with the reason and effective time', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-current-commission');

    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '3.5' } });
    fireEvent.change(screen.getByLabelText('New maximum per order'), { target: { value: '80' } });
    fireEvent.change(screen.getByLabelText('New minimum top-up'), { target: { value: '600' } });
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'Launch review' } });
    fireEvent.change(screen.getByLabelText('Effective time'), { target: { value: '2030-01-15T09:30' } });
    expect(screen.getByText('PKR 80')).toBeTruthy(); // the "after this change" column

    fireEvent.click(screen.getByText('Save as a new version'));

    await waitFor(() => expect(update).toHaveBeenCalled());
    const body = update.mock.calls[0][0];
    expect(body).toMatchObject({ reason: 'Launch review', commission_basis_points: 350, max_fee_minor: 8000, minimum_topup_minor: 60000 });
    expect(new Date(body.effective_from as string).getFullYear()).toBe(2030);
  });
  it('re-reads the terms after a refused save, so the page shows what the server holds', async () => {
    const read = vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockRejectedValue(
      new ApiError('These are already the terms in force at that time.', 422, 'PAYG_PRICING_UNCHANGED'),
    );
    renderSection();
    expect(await screen.findByTestId('payg-current-commission')).toHaveProperty('textContent', '3%');
    expect(read).toHaveBeenCalledTimes(1);

    // The server now holds a newer version (another admin saved it).
    read.mockResolvedValue(view({ current: { ...defaults, version: 15, commission_basis_points: 400, commission_percent: '4' } }));
    fireEvent.change(screen.getByLabelText('New commission percent'), { target: { value: '4' } });
    fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: 'Raise to 4 percent' } });
    fireEvent.click(screen.getByText('Save as a new version'));

    await waitFor(() => expect(read).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(screen.getByTestId('payg-current-commission').textContent).toBe('4%'));
  });
});
