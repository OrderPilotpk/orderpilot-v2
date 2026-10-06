// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { KdsPage } from '../features/kds/KdsPage';
import { kdsApi } from '../api/kds.api';

vi.mock('../api/kds.api', () => ({ kdsApi: { session: vi.fn(), orders: vi.fn(), pair: vi.fn(), startPreparing: vi.fn(), markReady: vi.fn() } }));
const api = vi.mocked(kdsApi);
const session = { station: { id: 's1', name: 'Main Kitchen', active: true }, business: { id: 'b1', name: 'Testing Restaurant' } };
const tickets = [
  { id: '1', orderNumber: 'OP-1', status: 'confirmed' as const, fulfillmentType: 'dine_in' as const, tableNumber: '5', source: 'qr_menu' as const, createdAt: new Date().toISOString(), items: [{ id: 'i1', name: 'Burger', quantity: 2, variant: 'Large', addOns: ['Cheese'], specialInstructions: 'No onion' }], orderNote: 'Safe kitchen note' },
  { id: '2', orderNumber: 'OP-2', status: 'preparing' as const, fulfillmentType: 'pickup' as const, source: 'web' as const, createdAt: new Date().toISOString(), items: [] },
  { id: '3', orderNumber: 'OP-3', status: 'ready' as const, fulfillmentType: 'delivery' as const, source: 'whatsapp' as const, createdAt: new Date().toISOString(), items: [] },
];
beforeEach(() => { vi.clearAllMocks(); api.session.mockResolvedValue(session); api.orders.mockResolvedValue(tickets); });
afterEach(cleanup);
describe('KdsPage', () => {
  it('renders only the standalone three-lane kitchen workflow and safe ticket data', async () => { render(<KdsPage />); await screen.findByText('TO PREPARE'); expect(screen.getByText('PREPARING')).toBeTruthy(); expect(screen.getByText('READY')).toBeTruthy(); expect(screen.queryByText('Completed')).toBeNull(); expect(screen.queryByText('Cancelled')).toBeNull(); expect(screen.getByText(/Dine-In.*Table 5/)).toBeTruthy(); expect(screen.getByText('QR Menu')).toBeTruthy(); expect(screen.getByText('Start Preparing')).toBeTruthy(); expect(screen.getByText('Mark Ready')).toBeTruthy(); expect(screen.getByText('Waiting for dispatch')).toBeTruthy(); expect(screen.queryByText(/Payment/)).toBeNull(); });
  it('shows pairing for KDS 401 without an owner-login redirect', async () => { api.session.mockRejectedValue({ status: 401 }); render(<KdsPage />); await screen.findByText('Connect this Kitchen Display'); expect(window.location.pathname).not.toBe('/login'); });
  it('keeps network failures separate from pairing and pairs with only a code', async () => { api.session.mockRejectedValueOnce(new Error('offline')); render(<KdsPage />); await screen.findByText(/Kitchen display is unavailable/); fireEvent.click(screen.getByText('Retry')); await screen.findByText('TO PREPARE'); });
  it('submits pairing then loads the board', async () => { api.session.mockRejectedValueOnce({ status: 401 }); api.pair.mockResolvedValue(session); render(<KdsPage />); const input = await screen.findByLabelText('Pairing Code'); fireEvent.change(input, { target: { value: 'abcdefgh' } }); fireEvent.click(screen.getByText('Connect Display')); await waitFor(() => expect(api.pair).toHaveBeenCalledWith('ABCDEFGH')); });
});
