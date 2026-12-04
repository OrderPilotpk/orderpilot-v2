// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { Sidebar } from '../components/layout/Sidebar';
import { BillingPage } from '../features/billing/BillingPage';
import { SettingsRoute } from '../features/settings/SettingsRoute';
import { SettingsPage } from '../features/settings/SettingsPage';
import { BillingTransactions } from '../features/settings/components/BillingTransactions';
import { RecentActivity } from '../features/settings/components/RecentActivity';
import { walletBillingApi } from '../features/settings/api/walletBillingApi';
import { workspaceApi } from '../api/workspace.api';
import { useWorkspaceStore } from '../store/workspace.store';

// The sidebar counts customers who replied in a chat the team took over; these tests are not about the inbox.
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});
vi.mock('../api/workspace.api', () => ({
  workspaceApi: { getWorkspace: vi.fn(), updateWorkspace: vi.fn(), getTableOrderingSettings: vi.fn(), getStorefrontDomain: vi.fn() },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { features: { baileys_gateway: true, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(), isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), switchToBaileys: vi.fn(), revokeMetaSession: vi.fn() }),
}));
// The billing screens themselves are covered elsewhere; here only the wiring around them is under test.
vi.mock('../features/settings/components/BillingModeSwitch', () => ({ BillingModeSwitch: () => <div data-testid="billing-mode-switch" /> }));
vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return { ...actual, walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn(), getTransactions: vi.fn(), getTopUpProof: vi.fn() } };
});

const wallet = vi.mocked(walletBillingApi);

function openAs(role: string, vertical = 'restaurant') {
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id: 'a', role } as any]);
  s.setWorkspace({ id: 'a', name: 'Hub', vertical, timezone: 'Asia/Karachi', features: {} } as any);
  s.setUser({ role: role as any });
}

function Where() {
  const l = useLocation();
  return <div data-testid="where">{l.pathname}{l.search}</div>;
}

const client = () => new QueryClient({ defaultOptions: { queries: { retry: false } } });

beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); });
afterEach(cleanup);

describe('Wallet & Billing in the restaurant sidebar', () => {
  it('is a direct entry for owners and managers, next to Settings', () => {
    for (const role of ['owner', 'manager']) {
      openAs(role);
      const view = render(<MemoryRouter><Sidebar /></MemoryRouter>);
      const link = screen.getAllByText('Wallet & Billing')[0].closest('a');
      expect(link?.getAttribute('href')).toBe('/billing');
      expect(screen.getAllByText('Settings').length).toBeGreaterThan(0);
      view.unmount();
    }
  });

  it('is not shown to other roles, and not added to other business types', () => {
    openAs('staff');
    const staff = render(<MemoryRouter><Sidebar /></MemoryRouter>);
    expect(screen.queryByText('Wallet & Billing')).toBeNull();
    staff.unmount();

    openAs('owner', 'salon');
    render(<MemoryRouter><Sidebar /></MemoryRouter>);
    expect(screen.queryByText('Wallet & Billing')).toBeNull();
  });
});

describe('the /billing route', () => {
  const page = () => render(
    <MemoryRouter initialEntries={['/billing']}>
      <Routes><Route path="/billing" element={<BillingPage />} /><Route path="/dashboard" element={<div data-testid="dashboard" />} /></Routes>
    </MemoryRouter>,
  );

  it('opens for owners and managers', () => {
    for (const role of ['owner', 'manager']) {
      openAs(role);
      const view = page();
      expect(screen.getByTestId('billing-page')).toBeTruthy();
      expect(screen.getByRole('heading', { name: 'Wallet & Billing' })).toBeTruthy();
      expect(screen.getByTestId('billing-mode-switch')).toBeTruthy();
      view.unmount();
    }
  });

  it('sends every other role to the dashboard', () => {
    for (const role of ['staff', 'kitchen', '']) {
      openAs(role);
      const view = page();
      expect(screen.queryByTestId('billing-page')).toBeNull();
      expect(screen.getByTestId('dashboard')).toBeTruthy();
      view.unmount();
    }
  });
});

describe('old Billing links in Settings', () => {
  const settingsRoute = (url: string) => render(
    <QueryClientProvider client={client()}>
      <MemoryRouter initialEntries={[url]}>
        <Routes>
          <Route path="/settings" element={<SettingsRoute />} />
          <Route path="/billing" element={<div data-testid="billing-target" />} />
        </Routes>
        <Where />
      </MemoryRouter>
    </QueryClientProvider>,
  );

  it.each([
    ['/settings?tab=billing_usage', '/billing'],
    ['/settings?tab=billing', '/billing'],
    ['/settings?tab=billing_usage&section=transactions', '/billing?section=transactions'],
    ['/settings?tab=billing&section=whatsapp', '/billing?section=whatsapp'],
    ['/settings?tab=billing_usage&section=features', '/billing?section=features'],
  ])('redirects %s to %s for a restaurant owner and manager', async (from, to) => {
    for (const role of ['owner', 'manager']) {
      openAs(role);
      const view = settingsRoute(from);
      expect(await screen.findByTestId('billing-target')).toBeTruthy();
      expect(screen.getByTestId('where').textContent).toBe(to);
      view.unmount();
    }
  });

  it('never forwards an unknown section, and does not redirect users who may not see billing', async () => {
    openAs('owner');
    const a = settingsRoute('/settings?tab=billing_usage&section=%3Cscript%3E');
    expect(await screen.findByTestId('billing-target')).toBeTruthy();
    expect(screen.getByTestId('where').textContent).toBe('/billing');
    a.unmount();

    openAs('staff');
    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue({} as any);
    const b = settingsRoute('/settings?tab=billing_usage');
    expect(screen.queryByTestId('billing-target')).toBeNull();
    expect(screen.getByTestId('where').textContent).toBe('/settings?tab=billing_usage');
    b.unmount();
  });

  it('leaves other business types and other settings tabs alone', () => {
    openAs('owner', 'salon');
    const a = settingsRoute('/settings?tab=billing_usage');
    expect(screen.queryByTestId('billing-target')).toBeNull();
    a.unmount();

    openAs('owner');
    settingsRoute('/settings?tab=profile');
    expect(screen.queryByTestId('billing-target')).toBeNull();
  });
});

describe('Settings tabs', () => {
  const settings = () => render(
    <QueryClientProvider client={client()}>
      <MemoryRouter initialEntries={['/']}><Routes><Route path="/" element={<SettingsPage />} /></Routes></MemoryRouter>
    </QueryClientProvider>,
  );

  it('no longer has the OrderPilot Billing tab for a restaurant', () => {
    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue({} as any);
    openAs('owner');
    settings();
    expect(screen.queryByRole('tab', { name: 'OrderPilot billing' })).toBeNull();
  });

  it('keeps it for other business types (their navigation is not changed)', () => {
    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue({} as any);
    openAs('owner', 'salon');
    settings();
    expect(screen.getByRole('tab', { name: 'OrderPilot billing' })).toBeTruthy();
  });
});

describe('activity: a transaction appears once', () => {
  const claim = (over: Record<string, unknown>) => ({
    id: 'c', amount_minor: 100_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-1', status: 'pending_verification', notes: null,
    submitted_at: '2026-12-01T10:00:00+00:00', verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, has_proof: true, ...over,
  });
  const ledger = (over: Record<string, unknown>) => ({
    id: Math.random().toString(36).slice(2), type: 'credit', amount_minor: 300_000, balance_delta_minor: 300_000, reserved_delta_minor: 0, balance_after_minor: 300_000,
    currency: 'PKR', source_type: 'wallet_topup', source_id: 'v', order_number: null, reference: 'JC-V', reverses_transaction_id: null, reason: null,
    created_at: '2026-12-01T09:00:00+00:00', ...over,
  });
  const mock = () => {
    wallet.getTopUps.mockResolvedValue({
      data: [claim({ id: 'p', status: 'pending_verification', reference: 'JC-P' }), claim({ id: 'r', status: 'rejected', reference: 'JC-R', rejection_reason: 'Reference not found' }), claim({ id: 'v', status: 'verified', reference: 'JC-V', amount_minor: 300_000 })],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 3 },
    } as any);
    wallet.getTransactions.mockResolvedValue({ data: [ledger({}), ledger({ type: 'debit', source_type: 'restaurant_order', source_id: 'o1', order_number: 'OP-1', balance_delta_minor: -2_500, amount_minor: 2_500, reference: null, id: 'd1' })], meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 } } as any);
  };
  const mountIn = (ui: React.ReactElement) => render(<QueryClientProvider client={client()}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);

  it('recent activity shows the latest few entries with plain labels and lists a verified top-up only as "Money added"', async () => {
    openAs('owner');
    mock();
    const onViewAll = vi.fn();
    mountIn(<RecentActivity onViewAll={onViewAll} />);

    await screen.findAllByTestId('ledger-row');
    const text = screen.getByTestId('recent-activity').textContent!;
    expect(text).toContain('Money added');
    expect(text).toContain('Commission charged');
    expect(text).toContain('Top-up awaiting verification');
    expect(text).toContain('Top-up rejected');
    expect(screen.getAllByTestId('activity-topup-request')).toHaveLength(2);        // pending and rejected only
    expect((text.match(/JC-V/g) ?? []).length).toBe(1);                              // the verified top-up is not listed twice
    fireEvent.click(screen.getByTestId('view-all-activity'));
    expect(onViewAll).toHaveBeenCalled();
  });

  it('says what each top-up amount means: pending and rejected amounts are never read as money in the wallet', async () => {
    openAs('owner');
    mock();
    mountIn(<RecentActivity onViewAll={() => undefined} />);
    await screen.findAllByTestId('activity-topup-request');
    const amounts = screen.getAllByTestId('claim-amount').map((e) => e.textContent);
    expect(amounts).toEqual(['Rs. 1,000.00', 'Rs. 1,000.00']);                                 // plain amounts, never a +/-
    expect(screen.getAllByTestId('claim-caption').map((e) => e.textContent)).toEqual(['Pending verification', 'Not added to wallet']);
    expect(screen.getByTestId('recent-activity').textContent).not.toMatch(/-Rs\. 1,000\.00/);   // no false debit for a rejected top-up
    expect(screen.getAllByTestId('ledger-amount')[0].textContent).toBe('+Rs. 3,000.00');   // only the verified ledger credit is a plus
    cleanup();

    mock();
    mountIn(<BillingTransactions />);
    await screen.findAllByTestId('topup-row');
    expect(screen.getAllByTestId('claim-amount').map((e) => e.textContent)).toEqual(['Rs. 1,000.00', 'Rs. 1,000.00']);
    fireEvent.click(screen.getByRole('button', { name: 'Top-up requests' }));
    expect(screen.getAllByTestId('claim-amount').map((e) => e.textContent?.replace(/\s+via.*/, ''))).toEqual(['Rs. 1,000.00 pending', 'Rs. 1,000.00 not added', 'Rs. 3,000.00 added']);
  });

  it('tells the owner when top-up requests could not be loaded instead of silently omitting pending ones', async () => {
    openAs('owner');
    wallet.getTopUps.mockRejectedValue(new Error('down'));
    wallet.getTransactions.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } } as any);
    mountIn(<RecentActivity onViewAll={() => undefined} />);
    expect(await screen.findByTestId('requests-error')).toBeTruthy();
    expect(screen.queryByTestId('ledger-empty')).toBeNull();     // no "no activity yet" claim while requests are unknown
  });

  it('orders the feed newest first by the time of each event, whatever kind of entry it is', async () => {
    openAs('owner');
    // A request rejected on 18 Nov must NOT sit above a verified credit from 19 Nov, and a pending request from 20 Nov sits on top.
    wallet.getTopUps.mockResolvedValue({
      data: [
        claim({ id: 'rej', status: 'rejected', reference: 'JC-REJ', submitted_at: '2026-11-17T09:00:00+00:00', rejected_at: '2026-11-18T09:00:00+00:00', rejection_reason: 'Reference not found' }),
        claim({ id: 'pen', status: 'pending_verification', reference: 'JC-PEN', submitted_at: '2026-11-20T09:00:00+00:00' }),
        claim({ id: 'v', status: 'verified', reference: 'JC-V', amount_minor: 300_000 }),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 3 },
    } as any);
    wallet.getTransactions.mockResolvedValue({
      data: [
        ledger({ id: 'credit', created_at: '2026-11-19T10:00:00+00:00' }),
        ledger({ id: 'debit', type: 'debit', source_type: 'restaurant_order', source_id: 'o1', order_number: 'OP-9', balance_delta_minor: -2_500, amount_minor: 2_500, reference: null, created_at: '2026-11-18T12:00:00+00:00' }),
        ledger({ id: 'old', source_id: 'old', reference: 'JC-OLD', created_at: '2026-11-18T09:00:00+00:00' }),   // same instant as the rejection: input order wins
      ],
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 3 },
    } as any);
    mountIn(<RecentActivity onViewAll={() => undefined} />);
    await screen.findAllByTestId('ledger-row');
    const order = Array.from(screen.getByTestId('recent-activity').querySelectorAll('li')).map((li) => li.querySelector('p')?.textContent);
    expect(order).toEqual(['Top-up awaiting verification', 'Money added', 'Commission charged', 'Money added', 'Top-up rejected']);
    // The rejected request (18 Nov 09:00) ties with the ledger credit "old" (18 Nov 09:00): the ledger row comes first (stable order).
    cleanup();
    mountIn(<BillingTransactions />);
    await screen.findAllByTestId('ledger-row');
    const full = Array.from(screen.getByTestId('billing-transactions').querySelectorAll('ul[aria-label="Wallet activity"] > li')).map((li) => li.querySelector('p')?.textContent);
    expect(full).toEqual(['Top-up awaiting verification', 'Money added', 'Commission charged', 'Money added', 'Top-up rejected']);
  });

  it('shows at most five recent entries', async () => {
    openAs('owner');
    wallet.getTopUps.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 } } as any);
    wallet.getTransactions.mockResolvedValue({ data: Array.from({ length: 9 }, (_, i) => ledger({ id: `l${i}`, source_id: `s${i}`, reference: `R${i}` })), meta: { current_page: 1, last_page: 2, per_page: 20, total: 9 } } as any);
    mountIn(<RecentActivity onViewAll={() => undefined} />);
    await screen.findAllByTestId('ledger-row');
    expect(screen.getAllByTestId('ledger-row')).toHaveLength(5);
  });

  it('the full history keeps status, reference, proof and pagination: a verified request enriches its ledger entry instead of repeating', async () => {
    openAs('owner');
    mock();
    wallet.getTopUps.mockImplementation(async (rawPage?: number) => { const page = rawPage ?? 1; return {
      data: page === 1 ? [claim({ id: 'p' }), claim({ id: 'r', status: 'rejected', reference: 'JC-R', rejection_reason: 'Reference not found' }), claim({ id: 'v', status: 'verified', reference: 'JC-V' })] : [claim({ id: 'old', status: 'reversed', reference: 'JC-OLD', reversal_reason: 'Bank recall' })],
      meta: { current_page: page, last_page: 2, per_page: 3, total: 4 },
    } as any; });
    wallet.getTopUpProof.mockResolvedValue(new Blob(['x']));
    mountIn(<BillingTransactions />);

    await screen.findAllByTestId('ledger-row');
    // Requests awaiting verification or rejected are listed once, at the top.
    const waiting = screen.getAllByTestId('topup-row');
    expect(waiting.map((r) => r.getAttribute('data-status'))).toEqual(['pending_verification', 'rejected']);
    expect(waiting[1].closest('li')!.textContent).toContain('Reference not found');
    expect(waiting[1].closest('li')!.textContent).toContain('Not added to wallet');
    // The verified top-up is a single "Money added" entry that carries its request's status and proof.
    const credit = screen.getAllByTestId('ledger-row').find((r) => r.getAttribute('data-type') === 'credit')!;
    expect(within(credit).getByTestId('request-detail').textContent).toContain('Added to wallet');
    expect(within(credit).getByRole('button', { name: 'View proof for top-up JC-V' })).toBeTruthy();
    expect(screen.getAllByText(/JC-V/)).toHaveLength(1);   // the reference is shown once (the ledger entry's own line)

    // "Top-up requests" is the request-centred view: every status, with its own pages.
    fireEvent.click(screen.getByRole('button', { name: 'Top-up requests' }));
    expect(screen.getAllByTestId('topup-row')).toHaveLength(3);
    expect(screen.getAllByTestId('topup-row').map((r) => r.getAttribute('data-status'))).toEqual(['pending_verification', 'rejected', 'verified']);
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(screen.getAllByTestId('topup-row')[0].getAttribute('data-status')).toBe('reversed'));
    expect(screen.getAllByTestId('topup-row')[0].textContent).toContain('Bank recall');
  });
});
