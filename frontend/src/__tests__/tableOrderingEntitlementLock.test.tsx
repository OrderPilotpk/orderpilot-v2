// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';

import { workspaceApi } from '../api/workspace.api';
import { TableOrderingPage } from '../features/tables/TableOrderingPage';
import { buildGoLive } from '../features/dashboard/goLive';
import { tableOrderingLock } from '../lib/tableOrderingState';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getWorkspace: vi.fn(),
    updateWorkspace: vi.fn(),
    getTableOrderingSettings: vi.fn(),
    getStorefrontDomain: vi.fn(),
  },
}));

const workspace = {
  id: 'biz_lock', name: 'Lock Test', slug: 'lock-test', vertical: 'restaurant', dineInEnabled: true,
  phone: '+923001234567', whatsappPhone: '+923001234567', email: 'o@example.com', address: 'Main', city: 'Hyderabad', area: 'A',
  description: 'd', openingTime24h: '12:00', closingTime24h: '03:00', hours: [], deliveryFee: 0, minOrder: 0, deliveryZones: [],
  paymentSettings: { cod_enabled: true, default_payment_method: 'cod' },
};

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/tables']}>
        <Routes><Route path="/tables" element={<TableOrderingPage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function setup(settings: Record<string, unknown>) {
  useWorkspaceStore.setState({
    currentWorkspace: workspace as any,
    currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
    setWorkspace: vi.fn(),
    setUser: vi.fn(),
  });
  (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.getTableOrderingSettings as any).mockResolvedValue(settings);
  (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
}

describe('tableOrderingLock (reads the entitlement refusal of GET /table-ordering/settings)', () => {
  it('is not a lock when the feature is available or only the owner switched it off', () => {
    expect(tableOrderingLock(undefined)).toEqual({ locked: false });
    expect(tableOrderingLock({ enabled: true, unavailable_reason: null })).toEqual({ locked: false });
    expect(tableOrderingLock({ enabled: false, unavailable_reason: 'OWNER_SETTING_OFF' })).toEqual({ locked: false });
  });

  it.each(['FEATURE_NOT_IN_PLAN', 'ACCOUNT_NOT_OPERATIONAL', 'ADDON_NOT_PURCHASED', 'ADMIN_OPT_IN_REQUIRED', 'FEATURE_NOT_AVAILABLE'])('locks on %s with a message', (code) => {
    const lock = tableOrderingLock({ unavailable_reason: code });
    expect(lock.locked).toBe(true);
    if (lock.locked) {
      expect(lock.message.length).toBeGreaterThan(20);
      expect(lock.title).toMatch(/Table QR ordering/);
    }
  });
});

describe('Table & QR page respects the table_ordering refusal', () => {
  beforeEach(() => vi.clearAllMocks());
  afterEach(() => cleanup());

  it('a monthly account whose plan lacks table ordering sees one clear message and no controls', async () => {
    setup({ enabled: false, unavailable_reason: 'FEATURE_NOT_IN_PLAN', tables: [], can_manage_credentials: true });
    renderPage();
    const note = await screen.findByTestId('table-ordering-locked');
    expect(note.getAttribute('data-reason')).toBe('FEATURE_NOT_IN_PLAN');
    expect(note.textContent).toMatch(/not part of your plan/i);
    // No dead controls: no switch, no add-table input, no save, no print.
    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.queryByPlaceholderText(/Table #/)).toBeNull();
    expect(screen.queryByRole('button', { name: /Save changes/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Add Table/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /Print all/ })).toBeNull();
  });

  it('PAYG / legacy restaurants that are entitled keep the full page unchanged', async () => {
    setup({ enabled: true, unavailable_reason: null, tables: [{ number: '1', persisted: true, active: true }], can_manage_credentials: false });
    renderPage();
    expect(await screen.findByText('Turn on table QR ordering')).toBeTruthy();
    expect(screen.queryByTestId('table-ordering-locked')).toBeNull();
    expect(screen.getByRole('switch', { name: 'Table QR ordering' })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Save changes/ })).toBeTruthy();
    expect(screen.getByPlaceholderText(/Table #/)).toBeTruthy();
  });

  it('an owner who merely switched the feature off keeps the page and the switch', async () => {
    setup({ enabled: false, unavailable_reason: 'OWNER_SETTING_OFF', tables: [], can_manage_credentials: true });
    renderPage();
    expect(await screen.findByText('Turn on table QR ordering')).toBeTruthy();
    expect(screen.queryByTestId('table-ordering-locked')).toBeNull();
  });
});

describe('get-live checklist', () => {
  it('has no table step when the lock leaves the table count unknown (null), and keeps it otherwise', () => {
    const base = { menuItemCount: 3, whatsappConnected: true, orderCount: 1, dineInEnabled: true };
    expect(buildGoLive({ ...base, tableCount: null }).steps.map((s) => s.id)).not.toContain('table');
    expect(buildGoLive({ ...base, tableCount: 0 }).steps.map((s) => s.id)).toContain('table');
  });
});
