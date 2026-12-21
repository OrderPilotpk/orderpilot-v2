// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';

import { workspaceApi } from '../api/workspace.api';
import { TableOrderingPage } from '../features/tables/TableOrderingPage';
import { tableRemovalConfirmText } from '../lib/tableOrderingState';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getWorkspace: vi.fn(),
    updateWorkspace: vi.fn(),
    getTableOrderingSettings: vi.fn(),
    updateTableOrderingSettings: vi.fn(),
    getStorefrontDomain: vi.fn(),
  },
}));

const workspace = {
  id: 'biz_qr', name: 'QR Test', slug: 'qr-test', vertical: 'restaurant', dineInEnabled: true,
  phone: '+923001234567', whatsappPhone: '+923001234567', email: 'o@example.com', address: 'Main', city: 'Hyderabad', area: 'A',
  description: 'd', openingTime24h: '12:00', closingTime24h: '03:00', hours: [], deliveryFee: 0, minOrder: 0, deliveryZones: [],
  paymentSettings: { cod_enabled: true, default_payment_method: 'cod' },
};

// GET while the owner has switched ordering off: the saved tables are listed, without QR credentials.
const offSettings = {
  enabled: false,
  unavailable_reason: 'OWNER_SETTING_OFF',
  tables: [{ number: '1', persisted: true, active: false }, { number: '2', persisted: true, active: false }],
  can_manage_credentials: true,
};

function renderPage() {
  useWorkspaceStore.setState({
    currentWorkspace: workspace as any,
    currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
    setWorkspace: vi.fn(),
    setUser: vi.fn(),
  });
  (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
  (workspaceApi.getTableOrderingSettings as any).mockResolvedValue(offSettings);
  (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
  (workspaceApi.updateTableOrderingSettings as any).mockResolvedValue({ ...offSettings, enabled: true });
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/tables']}>
        <Routes><Route path="/tables" element={<TableOrderingPage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('Table & QR: switching ordering off and on never drops tables silently', () => {
  beforeEach(() => vi.clearAllMocks());
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('shows the saved tables while off and saves them back on again without asking', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    renderPage();
    expect(await screen.findByText('2 tables')).toBeTruthy();

    fireEvent.click(screen.getByRole('switch', { name: 'Table QR ordering' }));
    fireEvent.click(screen.getByRole('button', { name: /Save changes/ }));

    await waitFor(() => expect(workspaceApi.updateTableOrderingSettings).toHaveBeenCalledTimes(1));
    expect(workspaceApi.updateTableOrderingSettings).toHaveBeenCalledWith({ enabled: true, tables: ['1', '2'] });
    expect(confirm).not.toHaveBeenCalled();
  });

  it('asks before a save that removes tables, naming how many QR codes stop working, and does not save on cancel', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    renderPage();
    await screen.findByText('2 tables');

    fireEvent.click(screen.getByRole('button', { name: 'Clear All' }));
    fireEvent.click(screen.getByRole('button', { name: /Save changes/ }));

    expect(confirm).toHaveBeenCalledTimes(1);
    expect(confirm.mock.calls[0][0]).toContain('2 printed QR codes will stop working');
    expect(workspaceApi.updateTableOrderingSettings).not.toHaveBeenCalled();
  });

  it('sends the explicit removal confirmation once the owner agrees', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    renderPage();
    await screen.findByText('2 tables');

    fireEvent.click(screen.getByRole('button', { name: 'Clear All' }));
    fireEvent.click(screen.getByRole('button', { name: /Save changes/ }));

    await waitFor(() => expect(workspaceApi.updateTableOrderingSettings).toHaveBeenCalledTimes(1));
    expect(workspaceApi.updateTableOrderingSettings).toHaveBeenCalledWith({ enabled: false, tables: [], confirm_table_removal: true });
  });

  it('words the confirmation for one table', () => {
    expect(tableRemovalConfirmText(['VIP-1'])).toBe('Saving will remove table VIP-1. 1 printed QR code will stop working. Remove it?');
  });
});
