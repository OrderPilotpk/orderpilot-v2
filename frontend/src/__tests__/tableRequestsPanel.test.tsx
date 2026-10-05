// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TableRequestsPanel } from '../features/orders/TableRequestsPanel';
import { tableRequestsApi } from '../api/tableRequests.api';

vi.mock('../api/tableRequests.api', () => ({ tableRequestsApi: { list: vi.fn(), acknowledge: vi.fn(), resolve: vi.fn() } }));
const api = vi.mocked(tableRequestsApi);
let root: Root | undefined;

afterEach(() => { root?.unmount(); document.body.innerHTML = ''; vi.clearAllMocks(); });

describe('TableRequestsPanel', () => {
  it('shows operational table data and acknowledges then resolves requests', async () => {
    const item = { id: 'request-1', type: 'call_waiter' as const, status: 'requested' as const, reason: 'water_cutlery', tableNumber: '07', requestedAt: '2026-10-05T12:00:00Z' };
    api.list.mockResolvedValue([item]);
    api.acknowledge.mockResolvedValue({ ...item, status: 'acknowledged' });
    api.resolve.mockResolvedValue({ ...item, status: 'acknowledged' });
    const container = document.createElement('div'); document.body.appendChild(container);
    await act(async () => { root = createRoot(container); root.render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><TableRequestsPanel /></QueryClientProvider>); });
    await act(async () => { await Promise.resolve(); });
    expect(container.textContent).toContain('TABLE 07'); expect(container.textContent).toContain('Waiter requested'); expect(container.textContent).toContain('water / cutlery');
    await act(async () => { (Array.from(container.querySelectorAll('button')).find((button) => button.textContent === 'Acknowledge') as HTMLButtonElement).click(); });
    expect(api.acknowledge).toHaveBeenCalledWith('request-1', expect.anything());
    await act(async () => { (Array.from(container.querySelectorAll('button')).find((button) => button.textContent === 'Resolve') as HTMLButtonElement).click(); });
    expect(api.resolve).toHaveBeenCalledWith('request-1', expect.anything());
  });
});
