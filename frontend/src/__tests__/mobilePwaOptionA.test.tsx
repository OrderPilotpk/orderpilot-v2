// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { Topbar } from '../components/layout/Topbar';
import { HeaderDateFilter } from '../components/layout/HeaderDateFilter';
import { MobileBottomNav } from '../components/layout/MobileBottomNav';
import { useWorkspaceStore, defaultWorkspace } from '../store/workspace.store';
import { useNotificationStore } from '../store/notification.store';

vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({ connection: { status: 'connected' } }),
}));

function renderWithProviders(ui: React.ReactElement, route = '/orders') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[route]}>
        <Routes>
          <Route path="/dashboard" element={<>{ui}<div data-testid="home-screen">Home Screen</div></>} />
          <Route path="*" element={ui} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('Option A Mobile PWA Shell & Bottom Navigation', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: [], meta: { total: 0 } }),
    }) as any;
    useNotificationStore.getState().resetStore();
    useWorkspaceStore.setState({
      currentWorkspace: { ...defaultWorkspace, id: 'biz_pwa', name: 'Turkish Hub', vertical: 'restaurant' },
      currentUser: { id: 'u1', name: 'Test Account', email: 't@example.com', role: 'owner' } as any,
      businesses: [{ id: 'biz_pwa', name: 'Turkish Hub', vertical: 'restaurant', role: 'owner' }] as any,
    });
  });

  afterEach(() => cleanup());

  it('shows the slim Store header, Settings gear icon, and Back button on sub-pages in Topbar', () => {
    const primary = renderWithProviders(<Topbar />, '/orders');
    expect(primary.container.textContent).toContain('Turkish Hub');
    expect(screen.getByRole('link', { name: 'Settings' }).getAttribute('href')).toBe('/settings');
    primary.unmount();

    const subPage = renderWithProviders(<Topbar />, '/settings');
    const backBtn = screen.getByRole('button', { name: 'Back from Settings' });
    expect(backBtn).toBeTruthy();
    fireEvent.click(backBtn);
    expect(screen.getByTestId('home-screen')).toBeTruthy();
    subPage.unmount();
  });

  it('renders 4 primary vertical tabs plus More, and opens the More sheet respecting role permissions', () => {
    renderWithProviders(<MobileBottomNav />, '/orders');
    const nav = screen.getByTestId('mobile-bottom-nav');
    const links = within(nav).getAllByRole('link');
    expect(links.map((l) => l.getAttribute('href'))).toEqual([
      '/dashboard',
      '/orders',
      '/kitchen',
      '/customers',
    ]);

    fireEvent.click(within(nav).getByRole('button', { name: 'More sections' }));
    const sheet = screen.getByTestId('mobile-more-sheet');
    expect(within(sheet).getByText('Menu')).toBeTruthy();
    expect(within(sheet).getByText('Table Ordering')).toBeTruthy();
    expect(within(sheet).getByText('Wallet & Billing')).toBeTruthy();
  });

  it('hides owner-only More items such as Wallet & Billing from operators', () => {
    useWorkspaceStore.setState({
      currentUser: { id: 'u2', name: 'Staff', email: 's@example.com', role: 'operator' } as any,
    });

    renderWithProviders(<MobileBottomNav />, '/orders');
    fireEvent.click(screen.getByRole('button', { name: 'More sections' }));
    const sheet = screen.getByTestId('mobile-more-sheet');
    expect(within(sheet).queryByText('Wallet & Billing')).toBeNull();
    expect(within(sheet).getByText('Menu')).toBeTruthy();
  });

  it('anchors the HeaderDateFilter popover to the right edge on mobile so it does not clip off-screen', () => {
    renderWithProviders(<HeaderDateFilter />, '/customers');
    fireEvent.click(screen.getByTitle('Filter Customers by Date Range'));
    const popover = screen.getByTestId('date-filter-popover');
    expect(popover.className).toContain('right-0');
    expect(popover.className).not.toContain('left-0');
  });
});
