// @vitest-environment jsdom
import { describe, it, expect, afterEach, vi } from 'vitest';
import { render, screen, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const state: { connection: any; usage: any } = { connection: {}, usage: null };
vi.mock('../hooks/useWhatsAppConnection', () => ({ useWhatsAppConnection: () => ({ connection: state.connection }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: (sel: any) => sel({ currentWorkspace: { id: 'w1' } }) }));
vi.mock('../features/settings/api/whatsappUsageApi', async (orig) => ({
  ...(await orig<typeof import('../features/settings/api/whatsappUsageApi')>()),
  whatsappUsageApi: { get: vi.fn(async () => state.usage) },
}));

import { MetaPaymentBanner } from '../components/layout/MetaPaymentBanner';
import { META_BILLING_HUB_URL } from '../lib/billingDisplay';

const usage = (remaining: number, billsBy = 'you_directly') => ({
  period: { start: '2026-12-01T00:00:00+00:00', end: '2027-01-01T00:00:00+00:00' },
  numbers: [{ phone_number_id: 'n1', meta_bills: billsBy, free_service_allowance: { '2026-12': { allowance_limit: 1000, service_delivered: 1000 - remaining, allowance_used: 1000 - remaining, allowance_remaining: remaining, evidence_complete: true } } }],
});

function renderBanner() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MetaPaymentBanner /></QueryClientProvider>);
}

describe('Meta payment banner', () => {
  afterEach(() => cleanup());

  it('warns when the free messages are running low and links to Meta billing', async () => {
    state.connection = { transport: 'meta_cloud', status: 'connected' };
    state.usage = usage(150);
    renderBanner();
    const banner = await screen.findByTestId('meta-payment-banner');
    expect(banner.getAttribute('data-urgency')).toBe('low');
    expect(banner.textContent).toMatch(/running out/i);
    expect(screen.getByTestId('meta-payment-banner-link').getAttribute('href')).toBe(META_BILLING_HUB_URL);
  });

  it('says the free messages are used up when none are left', async () => {
    state.connection = { transport: 'meta_cloud', status: 'connected' };
    state.usage = usage(0);
    renderBanner();
    expect((await screen.findByTestId('meta-payment-banner')).getAttribute('data-urgency')).toBe('out');
  });

  it('stays hidden while plenty is left, when OrderPilot pays Meta, and off Meta', async () => {
    state.connection = { transport: 'meta_cloud', status: 'connected' };
    state.usage = usage(800);
    const a = renderBanner();
    await new Promise((r) => setTimeout(r, 30));
    expect(screen.queryByTestId('meta-payment-banner')).toBeNull();
    a.unmount();

    state.usage = usage(0, 'orderpilot');
    const b = renderBanner();
    await new Promise((r) => setTimeout(r, 30));
    expect(screen.queryByTestId('meta-payment-banner')).toBeNull();
    b.unmount();

    state.connection = { transport: 'baileys', status: 'connected' };
    state.usage = usage(0);
    renderBanner();
    await new Promise((r) => setTimeout(r, 30));
    expect(screen.queryByTestId('meta-payment-banner')).toBeNull();
  });
});
