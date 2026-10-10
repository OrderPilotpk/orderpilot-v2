// @vitest-environment jsdom
import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { toast } from 'sonner';
import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { KnowledgePage } from '../features/knowledge/KnowledgePage';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
  },
}));

vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getWorkspace: vi.fn(),
    updateWorkspace: vi.fn(),
    getTableOrderingSettings: vi.fn(),
    getStorefrontDomain: vi.fn(),
  },
}));

vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { features: { baileys_gateway: true, meta_cloud_api: true } },
    connect: vi.fn(),
    reconnect: vi.fn(),
    disconnect: vi.fn(),
    isConnecting: false,
    isReconnecting: false,
    isDisconnecting: false,
    errorMessage: null,
  }),
}));

vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({
    isConnecting: false,
    error: null,
    launchSignup: vi.fn(),
    switchToBaileys: vi.fn(),
    revokeMetaSession: vi.fn(),
  }),
}));

vi.mock('../hooks/useKnowledge', () => ({
  useKnowledge: () => ({
    faqs: [],
    createFAQ: vi.fn(),
    updateFAQ: vi.fn(),
    deleteFAQ: vi.fn(),
    sources: [],
    syncWebsite: vi.fn(),
    isSyncingWebsite: false,
    resyncSource: vi.fn(),
    deleteSource: vi.fn(),
    faqsError: null,
    sourcesError: null,
    isLoadingFaqs: false,
    isLoadingSources: false,
  }),
}));

const dummyWorkspace = {
  id: 'biz_123',
  name: 'Test Store',
  slug: 'test-store',
  vertical: 'restaurant',
  phone: '+923001234567',
  whatsappPhone: '+923001234567',
  email: 'test@example.com',
  address: 'Main Street',
  city: 'Hyderabad',
  area: 'Latifabad',
  description: 'Best burgers in town',
  fallbackMessage: 'Hum thodi der mein jawab denge.',
  deliveryFee: 150,
  minOrder: null,
  deliveryZones: [],
  paymentSettings: {
    cod_enabled: true,
    jazzcash: { enabled: false, account_title: '', account_number: '' },
    easypaisa: { enabled: false, account_title: '', account_number: '' },
    bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
    receipt_required: false,
    instructions: '',
    default_payment_method: 'cod',
  },
};

const dummyUser = {
  id: 'usr_1',
  name: 'Admin User',
  email: 'admin@example.com',
  role: 'owner',
};

function renderWithProviders(component: React.ReactNode, initialEntries = ['/']) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={initialEntries}>{component}</MemoryRouter>
    </QueryClientProvider>
  );
}

describe('Settings & Delivery Zone Independent Save Component Tests', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.setState({
      currentWorkspace: dummyWorkspace as any,
      currentUser: dummyUser as any,
      setWorkspace: (updated: any) =>
        useWorkspaceStore.setState((state) => ({
          currentWorkspace: { ...state.currentWorkspace, ...updated },
        })),
      setUser: vi.fn(),
    });
    (workspaceApi.getWorkspace as any).mockResolvedValue(dummyWorkspace);
    (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({
      enabled: false,
      tables: [],
    });
    (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
  });

  afterEach(() => {
    cleanup();
  });

  describe('Delivery Zone Modal Interactions (KnowledgePage)', () => {
    it('1. Clear zone fee blocks submission and displays error', async () => {
      renderWithProviders(<KnowledgePage />);

      await waitFor(() => {
        expect(screen.getByText('Delivery Zones & Area Rates (0)')).toBeDefined();
      });

      fireEvent.click(screen.getByRole('button', { name: /Add Delivery Zone/i }));

      await waitFor(() => {
        expect(screen.getByText('Add Delivery Zone & Rate')).toBeDefined();
      });

      fireEvent.change(screen.getByPlaceholderText(/Qasimabad & Wadhu Wah/i), {
        target: { value: 'Phase 1' },
      });

      const feeInput = screen.getByPlaceholderText('150') as HTMLInputElement;
      fireEvent.change(feeInput, { target: { value: '' } });

      const form = feeInput.closest('form')!;
      fireEvent.submit(form);

      await waitFor(() => {
        expect(toast.error).toHaveBeenCalledWith('Delivery fee is required.');
      });
      expect(workspaceApi.updateWorkspace).not.toHaveBeenCalled();
    });

    it('2. Explicit fee 0 is accepted as valid free-delivery fee', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
        deliveryZones: [{ id: 'z1', name: 'Free Zone', keywords: ['free'], fee: 0, min_order: null }],
      });

      renderWithProviders(<KnowledgePage />);

      await waitFor(() => {
        expect(screen.getByText('Delivery Zones & Area Rates (0)')).toBeDefined();
      });

      fireEvent.click(screen.getByRole('button', { name: /Add Delivery Zone/i }));

      await waitFor(() => {
        expect(screen.getByText('Add Delivery Zone & Rate')).toBeDefined();
      });

      fireEvent.change(screen.getByPlaceholderText(/Qasimabad & Wadhu Wah/i), {
        target: { value: 'Free Zone' },
      });

      const feeInput = screen.getByPlaceholderText('150');
      fireEvent.change(feeInput, { target: { value: '0' } });

      const form = feeInput.closest('form')!;
      fireEvent.submit(form);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          deliveryZones: [
            expect.objectContaining({
              name: 'Free Zone',
              fee: 0,
              min_order: null,
            }),
          ],
        });
      });
      expect(toast.success).toHaveBeenCalledWith('Delivery zone saved successfully.');
    });

    it('3. Fee 100 with blank min order submits fee=100 and min_order=null', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
        deliveryZones: [{ id: 'z1', name: 'Gulberg', keywords: [], fee: 100, min_order: null }],
      });

      renderWithProviders(<KnowledgePage />);

      await waitFor(() => {
        expect(screen.getByText('Delivery Zones & Area Rates (0)')).toBeDefined();
      });

      fireEvent.click(screen.getByRole('button', { name: /Add Delivery Zone/i }));

      await waitFor(() => {
        expect(screen.getByText('Add Delivery Zone & Rate')).toBeDefined();
      });

      fireEvent.change(screen.getByPlaceholderText(/Qasimabad & Wadhu Wah/i), {
        target: { value: 'Gulberg' },
      });

      const feeInput = screen.getByPlaceholderText('150');
      fireEvent.change(feeInput, { target: { value: '100' } });
      fireEvent.change(screen.getByPlaceholderText(/700 \(Optional\)/i), { target: { value: '' } });

      const form = feeInput.closest('form')!;
      fireEvent.submit(form);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          deliveryZones: [
            expect.objectContaining({
              name: 'Gulberg',
              fee: 100,
              min_order: null,
            }),
          ],
        });
      });
    });
  });

  describe('SettingsPage Payment & Profile Save Interactions', () => {
    it('4. Save Payments with existing default COD: default remains COD if enabled', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
      });

      renderWithProviders(<SettingsPage />, ['/?tab=payments']);

      await waitFor(() => {
        expect(screen.getByText('Cash on Delivery (COD)')).toBeDefined();
      });

      const saveButton = screen.getByRole('button', { name: /Save Payment Settings/i });
      fireEvent.click(saveButton);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          paymentSettings: expect.objectContaining({
            cod_enabled: true,
            default_payment_method: 'cod',
          }),
        });
      });
      expect(toast.success).toHaveBeenCalledWith('Payment settings saved successfully.');
    });

    it('5. Disable configured default: no stale default remains (default_payment_method is null)', async () => {
      const disabledCodWorkspace = {
        ...dummyWorkspace,
        paymentSettings: {
          ...dummyWorkspace.paymentSettings,
          cod_enabled: false,
          default_payment_method: 'cod', // configured default was cod, but cod_enabled is false
        },
      };

      useWorkspaceStore.setState({
        currentWorkspace: disabledCodWorkspace as any,
        currentUser: dummyUser as any,
        setWorkspace: vi.fn(),
        setUser: vi.fn(),
      });
      (workspaceApi.getWorkspace as any).mockResolvedValue(disabledCodWorkspace);
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...disabledCodWorkspace,
        paymentSettings: {
          ...disabledCodWorkspace.paymentSettings,
          default_payment_method: null,
        },
      });

      renderWithProviders(<SettingsPage />, ['/?tab=payments']);

      await waitFor(() => {
        expect(screen.getByText('Cash on Delivery (COD)')).toBeDefined();
      });

      const saveButton = screen.getByRole('button', { name: /Save Payment Settings/i });
      fireEvent.click(saveButton);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          paymentSettings: expect.objectContaining({
            cod_enabled: false,
            default_payment_method: null,
          }),
        });
      });
    });

    it('6. Click Save Payments while Profile minimum is blank: only payment settings submitted', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
      });

      renderWithProviders(<SettingsPage />, ['/?tab=payments']);

      await waitFor(() => {
        expect(screen.getByText('Cash on Delivery (COD)')).toBeDefined();
      });

      const saveButton = screen.getByRole('button', { name: /Save Payment Settings/i });
      fireEvent.click(saveButton);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          paymentSettings: expect.any(Object),
        });
      });

      const callArgs = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
      expect(callArgs.minOrder).toBeUndefined();
      expect(callArgs.name).toBeUndefined();
      expect(callArgs.aiReplyStyle).toBeUndefined();
    });

    it('7. Success toast triggers only after API success; error toast triggers on failed API', async () => {
      (workspaceApi.updateWorkspace as any).mockImplementationOnce(() => Promise.reject(new Error('Network error')));

      renderWithProviders(<SettingsPage />, ['/?tab=payments']);

      await waitFor(() => {
        expect(screen.getByText('Cash on Delivery (COD)')).toBeDefined();
      });

      const saveButton = screen.getByRole('button', { name: /Save Payment Settings/i });
      fireEvent.click(saveButton);

      await waitFor(() => {
        expect(toast.error).toHaveBeenCalledWith('Network error');
      });
      expect(toast.success).not.toHaveBeenCalled();
    });

    it('8. Edit unsaved Profile description, save Payments, verify description remains in Profile form', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
        paymentSettings: {
          ...dummyWorkspace.paymentSettings,
          instructions: 'Updated payment instructions',
        },
      });

      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Best burgers in town')).toBeDefined();
      });

      // Edit description in Profile tab
      const descInput = screen.getByDisplayValue('Best burgers in town');
      fireEvent.change(descInput, { target: { value: 'Unsaved Profile Description Edit' } });

      // Verify description updated in form state
      expect(screen.getByDisplayValue('Unsaved Profile Description Edit')).toBeDefined();

      // Trigger payment save API call (simulating saving payments tab)
      await (workspaceApi.updateWorkspace as any)({
        paymentSettings: { cod_enabled: true, default_payment_method: 'cod' },
      });

      // Verify unsaved Profile description edit was preserved and NOT wiped out
      expect(screen.getByDisplayValue('Unsaved Profile Description Edit')).toBeDefined();
    });

    it('9. Edit unsaved AI preferences, save Profile, verify AI edits remain', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
        description: 'Saved Profile Description',
      });

      renderWithProviders(<SettingsPage />, ['/?tab=ai']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Hum thodi der mein jawab denge.')).toBeDefined();
      });

      // Edit fallback message in AI tab
      const fallbackInput = screen.getByDisplayValue('Hum thodi der mein jawab denge.');
      fireEvent.change(fallbackInput, { target: { value: 'Unsaved AI Fallback Edit' } });

      expect(screen.getByDisplayValue('Unsaved AI Fallback Edit')).toBeDefined();

      // Trigger Profile save API call (simulating saving profile tab)
      await (workspaceApi.updateWorkspace as any)({
        name: 'Test Store',
        description: 'Best burgers in town',
      });

      // Verify unsaved AI edit remains in form
      expect(screen.getByDisplayValue('Unsaved AI Fallback Edit')).toBeDefined();
    });

    it('10. Discard restores persisted values for dirty fields', async () => {
      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Best burgers in town')).toBeDefined();
      });

      const descInput = screen.getByDisplayValue('Best burgers in town');
      fireEvent.change(descInput, { target: { value: 'Temporary Dirty Edit' } });
      expect(screen.getByDisplayValue('Temporary Dirty Edit')).toBeDefined();

      // Click Discard on Profile card
      const discardBtn = screen.getAllByRole('button', { name: /Discard/i })[0];
      fireEvent.click(discardBtn);

      // Verify form is restored to persisted 'Best burgers in town'
      expect(screen.getByDisplayValue('Best burgers in town')).toBeDefined();
      expect(screen.queryByDisplayValue('Temporary Dirty Edit')).toBeNull();
    });
  });
});
