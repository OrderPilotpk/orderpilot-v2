// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { AppShell } from '../components/layout/AppShell';
import { walletBannerView } from '../lib/billingDisplay';
import { billingSummaryApi, type BillingSummary } from '../features/settings/api/billingSummaryApi';

vi.mock('../features/settings/api/billingSummaryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/billingSummaryApi')>();
  return { ...actual, billingSummaryApi: { get: vi.fn() } };
});
vi.mock('../components/layout/Sidebar', () => ({ Sidebar: () => null }));
vi.mock('../components/layout/Topbar', () => ({ Topbar: () => null }));
vi.mock('../components/layout/WhatsAppReconnectBanner', () => ({ WhatsAppReconnectBanner: () => null }));
vi.mock('../features/alerts/OrderAlertCenter', () => ({ OrderAlertCenter: () => null }));
vi.mock('../hooks/useSubscription', () => ({ useSubscription: () => ({ subscription: undefined }) }));

const channel = (key: string, label: string, charged: boolean, open: boolean) => ({ key, label, charged, open });
const summary = (channels: ReturnType<typeof channel>[]): BillingSummary => ({
  billing_model: 'payg', timezone: 'Asia/Karachi', server_time: '2026-12-10T10:00:00+00:00',
  trial: { state: 'ended', started_at: null, ends_at: '2026-12-04T14:00:00+00:00' },
  ai_orders: { new_orders_permitted: false, reason_code: 'PREPAID_TOP_UP_REQUIRED', top_up_resolves: true },
  commission: { channels, current: null, after_trial: null, this_month: {} },
}) as unknown as BillingSummary;

const WA = channel('whatsapp_ai', 'WhatsApp', true, false);
const WEB = channel('web', 'Web menu', true, false);
const DINE = channel('table_qr', 'Dine-in (table QR)', true, false);
const freeWeb = channel('web', 'Web menu', false, true);
const freeDine = channel('table_qr', 'Dine-in (table QR)', false, true);

describe('walletBannerView', () => {
  it('keeps the WhatsApp wording when only WhatsApp is charged, or when there is no snapshot', () => {
    for (const s of [summary([WA, freeWeb, freeDine]), undefined, null]) {
      const v = walletBannerView(s);
      expect(v.headline).toBe('WhatsApp AI is paused — wallet top-up required.');
      expect(v.detail).toBe('Your orders, inbox and QR/Web ordering remain available.');
    }
  });

  it('names every paused channel and never says QR/Web remain available when all three are charged', () => {
    const v = walletBannerView(summary([WA, WEB, DINE]));
    expect(v.headline).toBe('New orders on WhatsApp, Web menu and Dine-in are paused — add funds to your wallet to take orders again.');
    expect(v.detail).toBe('Your orders and inbox remain available.');
  });

  it('handles each combination of charged channels', () => {
    expect(walletBannerView(summary([WA, WEB, freeDine]))).toEqual({
      headline: 'New orders on WhatsApp and Web menu are paused — add funds to your wallet to take orders again.',
      detail: 'Your orders and inbox remain available. New orders on Dine-in are still open.',
    });
    expect(walletBannerView(summary([WA, freeWeb, DINE]))).toEqual({
      headline: 'New orders on WhatsApp and Dine-in are paused — add funds to your wallet to take orders again.',
      detail: 'Your orders and inbox remain available. New orders on Web menu are still open.',
    });
    expect(walletBannerView(summary([channel('whatsapp_ai', 'WhatsApp', false, true), WEB, DINE]))).toEqual({
      headline: 'New orders on Web menu and Dine-in are paused — add funds to your wallet to take orders again.',
      detail: 'Your orders and inbox remain available. New orders on WhatsApp are still open.',
    });
    expect(walletBannerView(summary([channel('whatsapp_ai', 'WhatsApp', false, true), WEB, freeDine])).headline)
      .toBe('New orders on Web menu are paused — add funds to your wallet to take orders again.');
  });

  it('falls back to the WhatsApp wording when the wallet is not the blocker', () => {
    const s = summary([WA, WEB, DINE]);
    s.ai_orders.top_up_resolves = false;
    expect(walletBannerView(s).headline).toBe('WhatsApp AI is paused — wallet top-up required.');
  });
});

describe('the wallet banner in the app shell', () => {
  beforeEach(() => {
    localStorage.clear();
    vi.clearAllMocks();
    const store = useWorkspaceStore.getState();
    store.clearAuth();
    store.setBusinesses([{ id: 'a', role: 'owner', access: {
      billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient',
      new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED',
    } }] as any);
    store.setWorkspace({ id: 'a', name: 'Hub' } as any);
    store.setUser({ role: 'owner' as any });
  });
  afterEach(cleanup);

  const shell = () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
      <QueryClientProvider client={client}>
        <MemoryRouter><Routes><Route element={<AppShell />}><Route path="/" element={<div>page</div>} /></Route></Routes></MemoryRouter>
      </QueryClientProvider>,
    );
  };

  it('names the paused channels when web and dine-in are charged', async () => {
    vi.mocked(billingSummaryApi.get).mockResolvedValue(summary([WA, WEB, DINE]));
    shell();
    await waitFor(() => expect(screen.getByTestId('wallet-banner').textContent).toContain('New orders on WhatsApp, Web menu and Dine-in are paused'));
    const text = screen.getByTestId('wallet-banner').textContent ?? '';
    expect(text).toContain('Your orders and inbox remain available.');
    expect(text).not.toContain('QR/Web');
  });

  it('keeps the WhatsApp wording when only WhatsApp is charged, and while the snapshot cannot be read', async () => {
    vi.mocked(billingSummaryApi.get).mockRejectedValue(new Error('offline'));
    shell();
    expect(screen.getByTestId('wallet-banner').textContent).toContain('WhatsApp AI is paused — wallet top-up required.');
    await waitFor(() => expect(billingSummaryApi.get).toHaveBeenCalled());
    expect(screen.getByTestId('wallet-banner').textContent).toContain('QR/Web ordering remain available.');
  });
});
