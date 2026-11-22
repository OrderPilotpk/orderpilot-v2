// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { PaygWhatsAppUsage } from '../features/superadmin/finance/payg/PaygWhatsAppUsage';
import { utcMonthPeriod, waCoverageInfo } from '../features/superadmin/finance/payg/paygDisplay';
import type { WhatsAppNumberAdmin, WhatsAppUsageIndex } from '../features/superadmin/api/prepaidAdminApi';

const api = vi.hoisted(() => ({ whatsappUsageIndex: vi.fn() }));
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), prepaidAdminApi: api }));

const number = (over: Partial<WhatsAppNumberAdmin> = {}): WhatsAppNumberAdmin => ({
  phone_number_id: 'pn-1', delivered: 432, free: 420, billable: 12, unknown_pricing: 0, conflicting_pricing: 0, failed_not_delivered: 0,
  owners_seen: ['restaurant_direct'], delivered_by_category: { service: 420, utility: 12 }, months: {},
  cost: { by_currency: { USD: '0.55' }, estimated_complete: true, unresolved_market: 0, unresolved_category: 0, unresolved_rate: 0 }, ...over,
});
const restaurant = (id: string, name: string | null, numbers: WhatsAppNumberAdmin[]) => ({
  business: { id, name }, numbers, evidence_coverage: { status: 'complete', complete: true },
  orderpilot_borne: { estimated_pkr: '0', billable_messages: 0, priced_messages: 0, unpriced_messages: 0, unconverted_messages: 0, undetermined_messages: 0, complete: true },
  unknown_owner_billable_messages: 0, unknown_owner_undetermined_messages: 0, unresolved_messages: 0,
});
const index = (status: string, restaurants: ReturnType<typeof restaurant>[]): WhatsAppUsageIndex => ({
  period: { start: '2026-11-01T00:00:00Z', end: '2026-12-01T00:00:00Z', semantics: '[start,end)' }, basis: 'estimated', invoice_verified: false,
  evidence_coverage: { status, complete: status === 'complete' }, restaurants,
});

function mount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter><PaygWhatsAppUsage /></MemoryRouter></QueryClientProvider>);
}

beforeEach(() => api.whatsappUsageIndex.mockReset());
afterEach(cleanup);

describe('SuperAdmin cross-restaurant WhatsApp usage', () => {
  it('shows each restaurant number separately, as estimated, with a recorded (not verified) owner', async () => {
    api.whatsappUsageIndex.mockResolvedValue(index('period_in_progress', [
      restaurant('b1', 'Paid Kitchen', [number(), number({ phone_number_id: 'pn-2', delivered: 5, free: 5, billable: 0, owners_seen: ['orderpilot'], cost: { by_currency: {}, estimated_complete: true, unresolved_market: 0, unresolved_category: 0, unresolved_rate: 0 } })]),
      restaurant('b2', 'Second Cafe', [number({ phone_number_id: 'pn-3', owners_seen: [] })]),
    ]));
    mount();
    const rows = await screen.findAllByTestId('wa-index-row');
    expect(rows).toHaveLength(3);
    expect(within(rows[0]).getByText('pn-1')).toBeTruthy();
    expect(rows[0].textContent).toContain('USD 0.55');
    expect(rows[0].textContent).toContain('estimate');
    expect(rows[0].textContent).toContain('Recorded as billed to the restaurant');
    expect(rows[1].textContent).toContain('Recorded as billed to OrderPilot');
    expect(rows[1].textContent).toContain('None'); // no cost: shown as None, not a fabricated figure
    expect(rows[2].textContent).toContain('None seen');
    const text = document.body.textContent ?? '';
    expect(text).not.toMatch(/verified (direct )?(meta )?(billing|owner)/i);
    expect(text).not.toMatch(/\d+ (free )?(messages )?remaining/i);
    expect(screen.getByTestId('wa-index-note').textContent).toMatch(/Not an invoice/);
    expect(screen.getByTestId('wa-index-note').textContent).toMatch(/nothing here is charged to a restaurant wallet/);
  });

  it('flags an incomplete estimate and links the restaurant to its WhatsApp detail', async () => {
    api.whatsappUsageIndex.mockResolvedValue(index('before_first_retained_evidence', [
      restaurant('b1', 'Paid Kitchen', [number({ unknown_pricing: 2, cost: { by_currency: { USD: '0.10' }, estimated_complete: false, unresolved_market: 0, unresolved_category: 0, unresolved_rate: 1 } })]),
    ]));
    mount();
    const row = await screen.findByTestId('wa-index-row');
    expect(row.textContent).toContain('incomplete');
    expect(screen.getByTestId('wa-index-coverage-pill').textContent).toBe('Partial: before first evidence');
    const link = within(row).getByRole('link', { name: 'Paid Kitchen' });
    expect(link.getAttribute('href')).toBe('/admin/finance/restaurants/b1#whatsapp');
  });

  it('does not present capture-disabled or no-evidence periods as zero usage', async () => {
    api.whatsappUsageIndex.mockResolvedValue(index('capture_disabled', []));
    mount();
    const empty = await screen.findByTestId('wa-index-empty');
    expect(empty.textContent).toMatch(/Capture is off|capture is disabled/i);
    expect(empty.textContent).not.toMatch(/No restaurant has captured/);
    expect(screen.queryByTestId('wa-index-row')).toBeNull();
  });

  it('lists nothing extra for an ended, fully covered month with no usage', async () => {
    api.whatsappUsageIndex.mockResolvedValue(index('complete', []));
    mount();
    expect((await screen.findByTestId('wa-index-empty')).textContent).toMatch(/Restaurants without captured usage are not listed/);
  });

  it('requests this and last UTC month once each, without polling', async () => {
    api.whatsappUsageIndex.mockResolvedValue(index('complete', []));
    mount();
    await screen.findByTestId('wa-index-empty');
    expect(api.whatsappUsageIndex).toHaveBeenCalledTimes(1);
    const first = api.whatsappUsageIndex.mock.calls[0][0];
    fireEvent.click(screen.getByRole('button', { name: 'Last month' }));
    await waitFor(() => expect(api.whatsappUsageIndex).toHaveBeenCalledTimes(2));
    const second = api.whatsappUsageIndex.mock.calls[1][0];
    expect(second.end).toBe(first.start); // previous month ends where the current one starts
    expect(first.start.endsWith('-01T00:00:00.000Z')).toBe(true);
    fireEvent.click(screen.getByRole('button', { name: 'This month' }));
    await screen.findByTestId('wa-index-empty');
    expect(api.whatsappUsageIndex).toHaveBeenCalledTimes(2); // served from cache
  });

  it('shows loading and error states', async () => {
    api.whatsappUsageIndex.mockRejectedValueOnce(new Error('boom'));
    mount();
    expect(screen.getByTestId('loading')).toBeTruthy();
    expect((await screen.findByTestId('error-box')).textContent).toMatch(/could not be loaded/);
  });
});

describe('WhatsApp usage helpers', () => {
  it('maps coverage and fails closed on unknown statuses', () => {
    expect(waCoverageInfo('complete').usable).toBe(true);
    expect(waCoverageInfo('capture_disabled').usable).toBe(false);
    expect(waCoverageInfo('no_evidence').usable).toBe(false);
    expect(waCoverageInfo('mystery').usable).toBe(false);
  });
  it('computes UTC calendar months across a year boundary', () => {
    const p = utcMonthPeriod(-1, new Date('2026-01-15T12:00:00Z'));
    expect(p.start).toBe('2025-12-01T00:00:00.000Z');
    expect(p.end).toBe('2026-01-01T00:00:00.000Z');
    expect(p.label).toBe('December 2025');
  });
});
