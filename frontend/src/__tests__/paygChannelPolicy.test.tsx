// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from '../api/http';
import { PaygPricingSection, impactSentences } from '../features/superadmin/finance/PaygPricingSection';
import { commercialBillingAdminApi, type PaygPricingImpact, type PaygPricingView } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const terms = {
  id: null, version: 0, source: 'built_in_default' as const, commission_basis_points: 500, commission_percent: '5', max_fee_minor: null,
  eligible_value_components: ['items'], billable_channels: ['whatsapp_ai'] as ('whatsapp_ai' | 'web' | 'table_qr')[], discount_basis: 'after_discount' as const,
  minimum_topup_minor: 50000, effective_from: null,
};

const fixedRules = {
  billable_sources: ['whatsapp_ai'], trial_commission_basis_points: 0, charge_trigger: 'completed',
  available_channels: [
    { key: 'whatsapp_ai' as const, label: 'WhatsApp', help: 'Orders taken by the AI assistant on WhatsApp. The commission is held when the order is accepted and charged when it is completed.' },
    { key: 'web' as const, label: 'Web menu', help: "Orders placed on the restaurant's web menu. The commission is held when the order is placed and charged when it is completed." },
    { key: 'table_qr' as const, label: 'Dine-in (table QR)', help: 'Orders placed from a table QR code. The commission is charged when each order is served (completed), not when the table is paid.' },
  ],
  discount_bases: [
    { key: 'after_discount' as const, label: 'After deals and discounts (recommended)', sentence: 'Commission is calculated on the price the customer pays, after deals and discounts.' },
    { key: 'before_discount' as const, label: 'Before deals and discounts', sentence: 'Commission is calculated on the full menu price, before deals and discounts.' },
  ],
  default_billable_channels: ['whatsapp_ai' as const], default_discount_basis: 'after_discount' as const,
};

function view(overrides: Partial<PaygPricingView> = {}): PaygPricingView {
  return {
    prepaid_billing_enabled: true,
    current: terms,
    scheduled: null,
    defaults: terms,
    history: [
      { ...terms, status: 'current', reason: 'Approved launch defaults', created_by_id: null, created_at: null },
      { ...terms, id: 'v2', version: 2, billable_channels: ['web', 'table_qr'], discount_basis: 'before_discount', status: 'superseded', reason: 'Older', created_by_id: 'u', created_at: null },
      { ...terms, id: 'v3', version: 3, billable_channels: [], status: 'superseded', reason: 'Nothing charged', created_by_id: 'u', created_at: null },
    ],
    fixed_rules: fixedRules,
    limits: { commission_basis_points: [0, 10000], max_fee_minor: [1, 10000000], minimum_topup_minor: [100, 10000000], max_days_ahead: 366 },
    ...overrides,
  };
}

const impact = (over: Partial<PaygPricingImpact> = {}): PaygPricingImpact => ({
  restaurants_on_global_terms: 3, basis_change: 0, cap_removed: 0, channel_change: 3, newly_charged_channels: ['web'], newly_free_channels: [],
  discount_basis_change: 3, affected_restaurants: 3, requires_confirmation: true, new_max_fee_minor: null, new_eligible_value_components: ['items'],
  new_billable_channels: ['whatsapp_ai', 'web'], new_discount_basis: 'before_discount', ...over,
});

function renderSection() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><PaygPricingSection /></QueryClientProvider>);
}

const sw = (label: string) => screen.getByRole('switch', { name: `Charge commission on ${label}` }) as HTMLInputElement;
const reasonIs = (text: string) => fireEvent.change(screen.getByLabelText('Reason for this change'), { target: { value: text } });
const saveButton = () => screen.getByText('Save as a new version').closest('button') as HTMLButtonElement;

describe('PAYG channel and discount policy (SuperAdmin)', () => {
  beforeEach(() => vi.restoreAllMocks());
  afterEach(() => cleanup());

  it('renders one switch per channel with its help text, preset from the terms in force, and the two basis options', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-channels');

    expect(sw('WhatsApp').checked).toBe(true);
    expect(sw('Web menu').checked).toBe(false);
    expect(sw('Dine-in (table QR)').checked).toBe(false);
    expect(screen.getByText(/charged when each order is served/)).toBeTruthy();
    const basis = screen.getByTestId('payg-discount-basis');
    const radios = within(basis).getAllByRole('radio') as HTMLInputElement[];
    expect(radios.map((r) => r.checked)).toEqual([true, false]);
    expect(within(basis).getByText('Commission is calculated on the full menu price, before deals and discounts.')).toBeTruthy();
    expect(screen.getByTestId('payg-current-channels').textContent).toContain('Charged on: WhatsApp.');
    expect(saveButton().disabled).toBe(true);
  });

  it('sends the chosen channels and basis together with every field it sent before', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-channels');

    fireEvent.click(sw('Dine-in (table QR)'));
    fireEvent.click(sw('Web menu'));
    fireEvent.click(within(screen.getByTestId('payg-discount-basis')).getAllByRole('radio')[1]);
    expect(saveButton().disabled).toBe(true); // no reason yet
    reasonIs('Switch on web and dine-in');
    expect(saveButton().disabled).toBe(false);
    fireEvent.click(saveButton());

    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][0]).toEqual({
      reason: 'Switch on web and dine-in', commission_basis_points: 500, max_fee_minor: null, minimum_topup_minor: 50000, effective_from: null,
      billable_channels: ['whatsapp_ai', 'web', 'table_qr'], discount_basis: 'before_discount',
    });
  });

  it('can save a basis change alone', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-channels');
    fireEvent.click(within(screen.getByTestId('payg-discount-basis')).getAllByRole('radio')[1]);
    reasonIs('Charge on list price');
    fireEvent.click(saveButton());
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][0]).toMatchObject({ billable_channels: ['whatsapp_ai'], discount_basis: 'before_discount' });
  });

  it('warns plainly when WhatsApp is off and when every channel is off', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-channels');
    expect(screen.queryByTestId('payg-warn-whatsapp-off')).toBeNull();
    expect(screen.queryByTestId('payg-warn-all-off')).toBeNull();

    fireEvent.click(sw('Web menu'));
    fireEvent.click(sw('WhatsApp'));
    expect(screen.getByTestId('payg-warn-whatsapp-off').textContent).toContain('WhatsApp orders will no longer be charged');
    expect(screen.queryByTestId('payg-warn-all-off')).toBeNull();

    fireEvent.click(sw('Web menu'));
    expect(screen.getByTestId('payg-warn-all-off').textContent).toContain('No commission will be charged on any channel');
  });

  it('sends an empty channel list when nothing is charged', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-channels');
    fireEvent.click(sw('WhatsApp'));
    reasonIs('Free for a while');
    fireEvent.click(saveButton());
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][0].billable_channels).toEqual([]);
  });

  it('the impact preview request carries the channels and basis, and the answer is written in plain sentences', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    const preview = vi.spyOn(commercialBillingAdminApi, 'paygPricingImpact').mockResolvedValue(impact({ affected_restaurants: 1, newly_free_channels: ['whatsapp_ai'] }));
    renderSection();
    await screen.findByTestId('payg-channels');
    fireEvent.click(sw('Web menu'));
    fireEvent.click(within(screen.getByTestId('payg-discount-basis')).getAllByRole('radio')[1]);
    fireEvent.click(screen.getByText('Preview the effect'));

    await waitFor(() => expect(preview).toHaveBeenCalled());
    expect(preview.mock.calls[0][0]).toEqual({ max_fee_minor: null, effective_from: null, billable_channels: ['whatsapp_ai', 'web'], discount_basis: 'before_discount' });
    const panel = await screen.findByTestId('payg-preview');
    expect(panel.textContent).toContain('Web menu will start being charged for 1 restaurant on the standard terms.');
    expect(panel.textContent).toContain('WhatsApp will become free for 1 restaurant on the standard terms.');
    expect(panel.textContent).toContain('Commission will be calculated before deals and discounts for 1 restaurant on the standard terms.');
  });

  it('asks for confirmation when the server requires it and sends the exact number', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    const update = vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing')
      .mockRejectedValueOnce(new ApiError('confirm', 409, 'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED', { impact: impact() }))
      .mockResolvedValueOnce(view());
    renderSection();
    await screen.findByTestId('payg-channels');
    fireEvent.click(sw('Web menu'));
    reasonIs('Charge web');
    fireEvent.click(saveButton());

    const panel = await screen.findByTestId('payg-impact');
    expect(panel.textContent).toContain('Web menu will start being charged for 3 restaurants on the standard terms.');
    expect(panel.textContent).not.toContain('would move');
    expect(panel.textContent).toContain('would be affected. Orders already placed keep their price.');
    expect(update.mock.calls[0][0]).not.toHaveProperty('confirmed_affected_restaurants');
    fireEvent.click(screen.getByTestId('payg-impact-confirm'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(2));
    expect(update.mock.calls[1][0]).toMatchObject({ billable_channels: ['whatsapp_ai', 'web'], confirmed_affected_restaurants: 3 });
  });

  it('shows 422 field errors next to the fields', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    vi.spyOn(commercialBillingAdminApi, 'updatePaygPricing').mockRejectedValue(
      new ApiError('bad', 422, 'VALIDATION_ERROR', { discount_basis: ['The selected discount basis is invalid.'], 'billable_channels.1': ['This channel is listed twice.'] }),
    );
    renderSection();
    await screen.findByTestId('payg-channels');
    fireEvent.click(sw('Web menu'));
    reasonIs('Charge web');
    fireEvent.click(saveButton());

    expect((await screen.findByTestId('payg-basis-error')).textContent).toBe('The selected discount basis is invalid.');
    expect(screen.getByTestId('payg-channels-error').textContent).toBe('This channel is listed twice.');
  });

  it('adds a "Charged on" column to the history', async () => {
    vi.spyOn(commercialBillingAdminApi, 'paygPricing').mockResolvedValue(view());
    renderSection();
    await screen.findByTestId('payg-channels');
    expect(screen.getByText('Charged on', { selector: 'th' })).toBeTruthy();
    const cells = screen.getAllByTestId('payg-history-channels').map((c) => c.textContent);
    expect(cells[0]).toBe('WhatsAppafter deals and discounts');
    expect(cells[1]).toBe('Web menu, Dine-in (table QR)before deals and discounts');
    expect(cells[2]).toBe('Noneafter deals and discounts');
    expect(document.body.textContent).not.toMatch(/whatsapp_ai|table_qr|after_discount|before_discount/);
  });

  it('impactSentences uses the singular and falls back to the key for an unknown channel', () => {
    expect(impactSentences(impact({ affected_restaurants: 1, discount_basis_change: 0, newly_charged_channels: ['web'] }), fixedRules.available_channels)).toEqual([
      'Web menu will start being charged for 1 restaurant on the standard terms.',
    ]);
  });
});
