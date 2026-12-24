// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { whatsappUsageApi } from '../features/settings/api/whatsappUsageApi';
import { billingSummaryApi } from '../features/settings/api/billingSummaryApi';
import { whatsappApi, type WhatsAppConnectionData } from '../api/whatsapp.api';
import { BillingWhatsAppUsage, USAGE_REFRESH } from '../features/settings/components/BillingWhatsAppUsage';
import { WhatsAppUsageSummary } from '../features/settings/components/WhatsAppUsageSummary';

vi.mock('../features/settings/api/whatsappUsageApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/whatsappUsageApi')>();
  return { ...actual, whatsappUsageApi: { get: vi.fn() } };
});

vi.mock('../features/settings/api/billingSummaryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/billingSummaryApi')>();
  return { ...actual, billingSummaryApi: { get: vi.fn() } };
});

vi.mock('../api/whatsapp.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/whatsapp.api')>();
  return { ...actual, whatsappApi: { ...actual.whatsappApi, getConnection: vi.fn() } };
});

const usageApi = vi.mocked(whatsappUsageApi);
const summaryApi = vi.mocked(billingSummaryApi);
const connectionApi = vi.mocked(whatsappApi);

const metaConnection = (): WhatsAppConnectionData => ({
  status: 'connected',
  transport: 'meta_cloud',
  phone: '+923001234567',
  metaPhoneNumberId: '123456789',
  coexEnabled: false,
  coexStatus: null,
  metaWabaId: 'waba-123',
  qrCode: null,
  connectedAt: '2026-12-01T00:00:00Z',
  lastSeenAt: '2026-12-20T00:00:00Z',
  lastError: null,
});

const baileysConnection = (): WhatsAppConnectionData => ({
  status: 'connected',
  transport: 'baileys',
  phone: '+923001234567',
  qrCode: null,
  connectedAt: '2026-12-01T00:00:00Z',
  lastSeenAt: '2026-12-20T00:00:00Z',
  lastError: null,
});

const disconnectedConnection = (): WhatsAppConnectionData => ({
  status: 'disconnected',
  transport: 'baileys',
  phone: null,
  qrCode: null,
  connectedAt: null,
  lastSeenAt: null,
  lastError: null,
});

const mockUsage = (transport: 'meta_cloud' | 'baileys' = 'meta_cloud') => ({
  period: { start: '2026-12-01T00:00:00Z', end: '2027-01-01T00:00:00Z', semantics: 'this_month' },
  evidence_coverage: { status: 'complete', complete: true, note: null },
  charged_to_wallet: false as const,
  note: '',
  numbers: [
    {
      phone_number_id: '123456789',
      delivered: 500,
      free: 450,
      free_by_reason: {},
      billable: 50,
      billable_by_category: { marketing: 10, utility: 20, authentication: 10, service: 10 },
      delivered_by_category: { marketing: 100, utility: 200, authentication: 100, service: 100 },
      failed_not_delivered: 0,
      free_service_allowance: {
        '2026-12': {
          allowance_limit: 1000,
          allowance_used: 100,
          allowance_remaining: 900,
          service_delivered: 100,
          evidence_complete: true,
        },
      },
      estimated_meta_charges: {},
      estimated_complete: true,
      unknown_pricing: 0,
      conflicting_pricing: 0,
      meta_bills: 'you_directly' as const,
      meta: transport === 'meta_cloud' ? { covered: true, synced_at: '2026-12-20T00:00:00Z', data_until: '2026-12-20T00:00:00Z', cost_reported: false, failing: false, free_tier_service: 100, free_entry_point: 0 } : null,
      delivery_reports: { last_received_at: '2026-12-20T00:00:00Z', last_hour: 5 },
      sent_by_orderpilot: 100,
    },
  ],
});

function open(id = 'biz-1') {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id, role: 'owner' }]);
  store.setWorkspace({ id, name: 'Restaurant', timezone: 'Asia/Karachi' } as any);
  store.setUser({ role: 'owner' as any });
}

function wrap(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);
}

beforeEach(() => {
  localStorage.clear();
  vi.clearAllMocks();
  USAGE_REFRESH.intervalMs = 0; // Disable auto-refresh in tests
  summaryApi.get.mockResolvedValue({ server_time: '2026-12-20T00:00:00Z', workspace_id: 'biz-1', billing_mode: 'payg', payg_active: true, payg_trial: null } as any);
});

afterEach(() => cleanup());

describe('WhatsApp usage billing by transport type', () => {
  describe('BillingWhatsAppUsage', () => {
    it('shows Meta payment card and allowance for Meta Cloud connection', async () => {
      open();
      connectionApi.getConnection.mockResolvedValue(metaConnection());
      usageApi.get.mockResolvedValue(mockUsage('meta_cloud'));
      wrap(<BillingWhatsAppUsage />);

      // Wait for data to load
      await waitFor(() => expect(usageApi.get).toHaveBeenCalled());

      // Meta payment card should be visible
      const metaCard = await screen.findByTestId('meta-billing-card');
      expect(metaCard).toBeTruthy();
      expect(within(metaCard).getByText(/Add a payment method/i)).toBeTruthy();

      // Free allowance should be visible in number card
      const numberCard = screen.getByTestId('usage-number');
      expect(within(numberCard).getByTestId('free-allowance')).toBeTruthy();
      expect(within(numberCard).getByTestId('allowance-remaining')).toBeTruthy();
      expect(within(numberCard).getByText(/900 of 1,000 left/)).toBeTruthy();

      // "Billed by Meta" should be visible
      expect(within(numberCard).getByTestId('billable')).toBeTruthy();
      expect(within(numberCard).getByText(/Billed by Meta:/)).toBeTruthy();

      // Baileys/no-connection cards should NOT be visible
      expect(screen.queryByTestId('baileys-connection-info')).toBeNull();
      expect(screen.queryByTestId('no-connection-info')).toBeNull();
    });

    it('shows Baileys info card and hides Meta UI for Baileys connection', async () => {
      open();
      connectionApi.getConnection.mockResolvedValue(baileysConnection());
      usageApi.get.mockResolvedValue(mockUsage('baileys'));
      wrap(<BillingWhatsAppUsage />);

      // Wait for data to load
      await waitFor(() => expect(usageApi.get).toHaveBeenCalled());

      // Baileys info card should be visible
      const baileysCard = await screen.findByTestId('baileys-connection-info');
      expect(baileysCard).toBeTruthy();
      expect(within(baileysCard).getByText(/WhatsApp Web/)).toBeTruthy();
      expect(within(baileysCard).getByText(/Meta does not charge per message/)).toBeTruthy();

      // Meta payment card should NOT be visible
      expect(screen.queryByTestId('meta-billing-card')).toBeNull();

      // Free allowance should NOT be visible in number card
      const numberCard = screen.getByTestId('usage-number');
      expect(within(numberCard).queryByTestId('free-allowance')).toBeNull();

      // "Billed by Meta" should NOT be visible
      expect(within(numberCard).queryByText(/Billed by Meta:/)).toBeNull();

      // Basic stats should still be visible
      expect(within(numberCard).getByTestId('delivered')).toBeTruthy();
      expect(within(numberCard).getByText('500')).toBeTruthy();
    });

    it('shows no-connection info and hides Meta UI when disconnected', async () => {
      open();
      connectionApi.getConnection.mockResolvedValue(disconnectedConnection());
      usageApi.get.mockResolvedValue(mockUsage('baileys'));
      wrap(<BillingWhatsAppUsage />);

      // Wait for data to load
      await waitFor(() => expect(usageApi.get).toHaveBeenCalled());

      // No-connection card should be visible
      const noConnectionCard = await screen.findByTestId('no-connection-info');
      expect(noConnectionCard).toBeTruthy();
      expect(within(noConnectionCard).getByText(/Settings → WhatsApp/)).toBeTruthy();

      // Meta payment card should NOT be visible
      expect(screen.queryByTestId('meta-billing-card')).toBeNull();

      // Baileys card should NOT be visible
      expect(screen.queryByTestId('baileys-connection-info')).toBeNull();
    });
  });

  describe('WhatsAppUsageSummary', () => {
    it('shows allowance for Meta Cloud connection', async () => {
      open();
      connectionApi.getConnection.mockResolvedValue(metaConnection());
      usageApi.get.mockResolvedValue(mockUsage('meta_cloud'));
      wrap(<WhatsAppUsageSummary onOpen={() => {}} />);

      // Wait for data to load
      await waitFor(() => expect(usageApi.get).toHaveBeenCalled());

      // Meta allowance should be visible
      const numbers = await screen.findByTestId('usage-summary-numbers');
      expect(numbers).toBeTruthy();
      expect(within(numbers).getByText(/100 of 1,000 free service messages used/)).toBeTruthy();

      // Meta wallet note should be visible
      expect(screen.getByText(/Meta's charges for messages are separate/)).toBeTruthy();

      // Baileys message should NOT be visible
      expect(screen.queryByTestId('usage-summary-baileys')).toBeNull();
    });

    it('shows Baileys message and hides Meta allowance for Baileys connection', async () => {
      open();
      connectionApi.getConnection.mockResolvedValue(baileysConnection());
      usageApi.get.mockResolvedValue(mockUsage('baileys'));
      wrap(<WhatsAppUsageSummary onOpen={() => {}} />);

      // Wait for data to load
      await waitFor(() => expect(usageApi.get).toHaveBeenCalled());

      // Baileys message should be visible
      const baileysMsg = await screen.findByTestId('usage-summary-baileys');
      expect(baileysMsg).toBeTruthy();
      expect(within(baileysMsg).getByText(/WhatsApp Web \(QR connection\)/)).toBeTruthy();
      expect(within(baileysMsg).getByText(/Meta does not charge per message/)).toBeTruthy();

      // Meta allowance should NOT be visible
      expect(screen.queryByTestId('usage-summary-numbers')).toBeNull();

      // Meta wallet note should NOT be visible
      expect(screen.queryByText(/Meta's charges for messages are separate/)).toBeNull();
    });

    it('shows connection prompt when disconnected', async () => {
      open();
      connectionApi.getConnection.mockResolvedValue(disconnectedConnection());
      usageApi.get.mockResolvedValue(mockUsage('baileys'));
      wrap(<WhatsAppUsageSummary onOpen={() => {}} />);

      // Wait for data to load
      await waitFor(() => expect(usageApi.get).toHaveBeenCalled());

      // Connection prompt should be visible
      const baileysMsg = await screen.findByTestId('usage-summary-baileys');
      expect(baileysMsg).toBeTruthy();
      expect(within(baileysMsg).getByText(/Connect your WhatsApp number/)).toBeTruthy();
    });
  });
});
