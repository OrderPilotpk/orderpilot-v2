// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { AiBusinessUsage } from '../features/superadmin/ai/AiBusinessUsage';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';
import { BusinessDetailHeader, ownerDashboardNavigation } from '../features/superadmin/components/BusinessDetailHeader';

const impersonate = vi.hoisted(() => vi.fn());
vi.mock('../hooks/useSuperAdmin', () => ({ useSuperAdminMutations: () => ({ impersonate }) }));

function wrap(node: React.ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>);
}

beforeEach(() => {
  vi.restoreAllMocks();
  localStorage.clear();
});
afterEach(() => cleanup());

describe('SuperAdmin AI usage: "Filter by AI enablement"', () => {
  it('sends 1 for Enabled and 0 for Disabled (the server only reads true booleans or 1 and 0)', async () => {
    vi.spyOn(adminAiApi, 'getModels').mockResolvedValue([] as any);
    const getBusinesses = vi.spyOn(adminAiApi, 'getBusinesses').mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } } as any);
    wrap(<AiBusinessUsage />);

    const select = await screen.findByLabelText('Filter by AI enablement');
    fireEvent.change(select, { target: { value: '1' } });
    await waitFor(() => expect(getBusinesses.mock.calls.some(([p]) => (p as any).ai_enabled === '1')).toBe(true));

    fireEvent.change(select, { target: { value: '0' } });
    await waitFor(() => expect(getBusinesses.mock.calls.some(([p]) => (p as any).ai_enabled === '0')).toBe(true));
    expect(getBusinesses.mock.calls.some(([p]) => ['true', 'false'].includes(String((p as any).ai_enabled)))).toBe(false);
  });
});

const business = {
  id: 'b1', name: 'Kebab House', type: 'restaurant', ownerName: 'Owner', email: 'o@x.pk', phone: '+923001234567',
  status: 'active', plan: 'Business', address: '', joinedAt: '', lastActiveAt: '',
};

describe('Business 360: "View as business"', () => {
  it('shows an opening state (never a blank screen) until the browser leaves for the owner dashboard', async () => {
    impersonate.mockResolvedValue({ business: { id: 'b1' } });
    const open = vi.spyOn(ownerDashboardNavigation, 'open').mockImplementation(() => undefined);
    wrap(<BusinessDetailHeader business={business} onSuspendClick={vi.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: /View as business/ }));

    const status = await screen.findByTestId('opening-owner-dashboard');
    expect(status.textContent).toContain('Opening Kebab House as its owner');
    expect(open).toHaveBeenCalledWith('/dashboard');
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBe('true');
    expect(localStorage.getItem('orderpilot_business_id')).toBe('b1');
  });

  it('shows a clear error and no opening screen when the server refuses', async () => {
    impersonate.mockRejectedValue(new Error('This business is suspended.'));
    const open = vi.spyOn(ownerDashboardNavigation, 'open').mockImplementation(() => undefined);
    wrap(<BusinessDetailHeader business={business} onSuspendClick={vi.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: /View as business/ }));

    expect(await screen.findByText('This business is suspended.')).toBeTruthy();
    expect(screen.queryByTestId('opening-owner-dashboard')).toBeNull();
    expect(open).not.toHaveBeenCalled();
    expect((screen.getByRole('button', { name: /View as business/ }) as HTMLButtonElement).disabled).toBe(false);
  });
});
