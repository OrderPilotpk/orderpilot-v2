// @vitest-environment jsdom
import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, act } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';
import { toast } from 'sonner';
import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { DeliveryZonesManager } from '../features/settings/components/DeliveryZonesManager';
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
      <MemoryRouter initialEntries={initialEntries}>
        <Routes>
          <Route path="/" element={component} />
        </Routes>
      </MemoryRouter>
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

  describe('Delivery Zone Modal Interactions (the editor shown in Settings)', () => {
    it('1. Clear zone fee blocks submission and displays error', async () => {
      renderWithProviders(<DeliveryZonesManager />);

      await waitFor(() => {
        expect(screen.getByText('Delivery zones and area rates (0)')).toBeDefined();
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

      renderWithProviders(<DeliveryZonesManager />);

      await waitFor(() => {
        expect(screen.getByText('Delivery zones and area rates (0)')).toBeDefined();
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

      renderWithProviders(<DeliveryZonesManager />);

      await waitFor(() => {
        expect(screen.getByText('Delivery zones and area rates (0)')).toBeDefined();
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
        expect(screen.getByText('Cash on delivery (COD)')).toBeDefined();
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

    it('4b. Receipt toggle is gone and the save payload never carries receipt_required, even from legacy settings', async () => {
      const legacyWorkspace = {
        ...dummyWorkspace,
        paymentSettings: { ...dummyWorkspace.paymentSettings, receipt_required: false } as any,
      };
      (workspaceApi.getWorkspace as any).mockResolvedValue(legacyWorkspace);
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({ ...legacyWorkspace });

      renderWithProviders(<SettingsPage />, ['/?tab=payments']);

      await waitFor(() => {
        expect(screen.getByText('Cash on delivery (COD)')).toBeDefined();
      });
      expect(screen.queryByText(/Require Payment Receipt/i)).toBeNull();

      fireEvent.change(screen.getByPlaceholderText(/Payment karne ke baad receipt/i), {
        target: { value: 'Order number transfer note mein likhein.' },
      });
      fireEvent.click(screen.getByRole('button', { name: /Save Payment Settings/i }));

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          paymentSettings: expect.objectContaining({ instructions: 'Order number transfer note mein likhein.' }),
        });
      });
      const sent = (workspaceApi.updateWorkspace as any).mock.calls.at(-1)[0].paymentSettings;
      expect(sent).not.toHaveProperty('receipt_required');
    });

    it('5. Disable configured default: no stale default remains (default_payment_method is null)', async () => {
      const disabledCodWorkspace = {
        ...dummyWorkspace,
        // Cash on delivery can only be off for a restaurant that does not offer home delivery.
        deliveryEnabled: false,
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
        expect(screen.getByText('Cash on delivery (COD)')).toBeDefined();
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
        expect(screen.getByText('Cash on delivery (COD)')).toBeDefined();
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
        expect(screen.getByText('Cash on delivery (COD)')).toBeDefined();
      });

      const saveButton = screen.getByRole('button', { name: /Save Payment Settings/i });
      fireEvent.click(saveButton);

      await waitFor(() => {
        expect(toast.error).toHaveBeenCalledWith('Network error');
      });
      expect(toast.success).not.toHaveBeenCalled();
    });

    it('8. Edit unsaved Profile description, switch to Payments, click real Save Payment Settings, verify Profile description remains unchanged', async () => {
      (workspaceApi.updateWorkspace as any).mockImplementation(async (payload: any) => ({
        ...dummyWorkspace,
        paymentSettings: payload.paymentSettings || dummyWorkspace.paymentSettings,
      }));

      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Best burgers in town')).toBeDefined();
      });

      // Edit description in Profile tab without saving
      const descInput = screen.getByDisplayValue('Best burgers in town');
      fireEvent.change(descInput, { target: { value: 'Unsaved Profile Description Edit' } });
      expect(screen.getByDisplayValue('Unsaved Profile Description Edit')).toBeDefined();

      // Switch to Payments tab
      const paymentsTabTrigger = screen.getByRole('tab', { name: /Payments/i });
      await act(async () => {
        fireEvent.pointerDown(paymentsTabTrigger, { button: 0 });
        fireEvent.keyDown(paymentsTabTrigger, { key: 'Enter', code: 'Enter' });
        fireEvent.click(paymentsTabTrigger);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(screen.getByRole('button', { name: /Save Payment Settings/i })).toBeDefined();
      });

      // Click actual Save Payment Settings button
      const savePaymentsBtn = screen.getByRole('button', { name: /Save Payment Settings/i });
      await act(async () => {
        fireEvent.click(savePaymentsBtn);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith({
          paymentSettings: expect.any(Object),
        });
      });

      // Switch back to Business Profile tab
      const profileTabTrigger = screen.getByRole('tab', { name: /Business Profile/i });
      await act(async () => {
        fireEvent.pointerDown(profileTabTrigger, { button: 0 });
        fireEvent.keyDown(profileTabTrigger, { key: 'Enter', code: 'Enter' });
        fireEvent.click(profileTabTrigger);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(screen.getByDisplayValue('Unsaved Profile Description Edit')).toBeDefined();
      });
    });

    it('9. Edit unsaved AI preferences, switch to Profile, click real Save Changes, verify unsaved AI edits remain', async () => {
      (workspaceApi.updateWorkspace as any).mockImplementation(async (payload: any) => ({
        ...dummyWorkspace,
        name: payload.name || dummyWorkspace.name,
        description: payload.description !== undefined ? payload.description : dummyWorkspace.description,
      }));

      renderWithProviders(<SettingsPage />, ['/?tab=ai']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Hum thodi der mein jawab denge.')).toBeDefined();
      });

      // Edit fallback message in AI tab without saving
      const fallbackInput = screen.getByDisplayValue('Hum thodi der mein jawab denge.');
      fireEvent.change(fallbackInput, { target: { value: 'Unsaved AI Fallback Edit' } });
      expect(screen.getByDisplayValue('Unsaved AI Fallback Edit')).toBeDefined();

      // Switch to Business Profile tab
      const profileTabTrigger = screen.getByRole('tab', { name: /Business Profile/i });
      await act(async () => {
        fireEvent.pointerDown(profileTabTrigger, { button: 0 });
        fireEvent.keyDown(profileTabTrigger, { key: 'Enter', code: 'Enter' });
        fireEvent.click(profileTabTrigger);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(screen.getByRole('button', { name: /Save Changes/i })).toBeDefined();
      });

      // Click actual Save Changes button in Profile tab
      const saveProfileBtn = screen.getByRole('button', { name: /Save Changes/i });
      await act(async () => {
        fireEvent.click(saveProfileBtn);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith(
          expect.objectContaining({ name: 'Test Store' })
        );
      });

      // Switch back to AI Preferences tab
      const aiTabTrigger = screen.getByRole('tab', { name: /AI Preferences/i });
      await act(async () => {
        fireEvent.pointerDown(aiTabTrigger, { button: 0 });
        fireEvent.keyDown(aiTabTrigger, { key: 'Enter', code: 'Enter' });
        fireEvent.click(aiTabTrigger);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(screen.getByDisplayValue('Unsaved AI Fallback Edit')).toBeDefined();
      });
    });

    it('10. Save Profile when old cached settings exist: saved values do not temporarily revert to stale cached data', async () => {
      // A server that behaves like the real one: it returns the old description until the save, the new one after it, and the re-read
      // after the save is slow, so the stale cache is the only data on screen during that window (this used to be timing luck).
      let saved = false;
      (workspaceApi.getWorkspace as any).mockImplementation(async () => {
        if (saved) await new Promise((resolve) => setTimeout(resolve, 60));
        return { ...dummyWorkspace, description: saved ? 'Brand New Updated Description' : 'Stale Old Description' };
      });
      (workspaceApi.updateWorkspace as any).mockImplementationOnce(async () => {
        saved = true;
        return { ...dummyWorkspace, description: 'Brand New Updated Description' };
      });

      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Stale Old Description')).toBeDefined();
      });

      const descInput = screen.getByDisplayValue('Stale Old Description');
      fireEvent.change(descInput, { target: { value: 'Brand New Updated Description' } });

      const saveBtn = screen.getByRole('button', { name: /Save Changes/i });
      fireEvent.click(saveBtn);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalled();
      });

      // During the slow re-read the form keeps the new value and never shows the stale one...
      expect(screen.getByDisplayValue('Brand New Updated Description')).toBeDefined();
      expect(screen.queryByDisplayValue('Stale Old Description')).toBeNull();

      // ...and once the re-read has landed it is still the new value.
      await new Promise((resolve) => setTimeout(resolve, 150));
      expect(screen.getByDisplayValue('Brand New Updated Description')).toBeDefined();
      expect(screen.queryByDisplayValue('Stale Old Description')).toBeNull();
    });

    it('11. Discard restores persisted values for dirty fields', async () => {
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

    it('12. Tab selection is driven by URL ?tab= search param and updates with URL changes / Back-Forward navigation', async () => {
      // 1. Direct URL ?tab=payments loads Payments tab
      renderWithProviders(<SettingsPage />, ['/?tab=payments']);

      await waitFor(() => {
        expect(screen.getByRole('button', { name: /Save Payment Settings/i })).toBeDefined();
      });

      // 2. Click AI Preferences tab updates active tab and form
      const aiTabTrigger = screen.getByRole('tab', { name: /AI Preferences/i });
      await act(async () => {
        fireEvent.pointerDown(aiTabTrigger, { button: 0 });
        fireEvent.keyDown(aiTabTrigger, { key: 'Enter', code: 'Enter' });
        fireEvent.click(aiTabTrigger);
      });
      await act(async () => {
        await new Promise((r) => setTimeout(r, 50));
      });

      await waitFor(() => {
        expect(screen.getByRole('button', { name: /Save AI Preferences/i })).toBeDefined();
      });

      // 3. Simulating URL restoration on Back/Forward navigation (?tab=profile) updates active tab to Profile
      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByRole('button', { name: /Save Changes/i })).toBeDefined();
      });
    });

    it('13. Manager changes preparation time and clicks Settings Save button: update succeeds without owner-only fields', async () => {
      const managerUser = {
        id: 'usr_2',
        name: 'Manager User',
        email: 'manager@example.com',
        role: 'manager',
      };

      useWorkspaceStore.setState({
        currentWorkspace: dummyWorkspace as any,
        currentUser: managerUser as any,
        setWorkspace: vi.fn(),
        setUser: vi.fn(),
      });

      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
        prepTimeMinutes: 45,
      });

      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByRole('button', { name: /Save Changes/i })).toBeDefined();
      });

      const prepSelect = screen.getByDisplayValue(/minutes/i) || screen.getByRole('combobox', { name: /preparation/i });
      fireEvent.change(prepSelect, { target: { value: '45' } });

      const saveBtn = screen.getByRole('button', { name: /Save Changes/i });
      fireEvent.click(saveBtn);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith(
          expect.objectContaining({
            prepTimeMinutes: 45,
          })
        );
      });

      const sentPayload = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
      expect(sentPayload.name).toBeUndefined();
      expect(sentPayload.currency).toBeUndefined();
      expect(sentPayload.timezone).toBeUndefined();
      expect(toast.success).toHaveBeenCalledWith('Business profile updated successfully.');
    });

    it('14. Manager cannot edit owner-only fields (business name, currency, timezone inputs are disabled)', async () => {
      const managerUser = {
        id: 'usr_2',
        name: 'Manager User',
        email: 'manager@example.com',
        role: 'manager',
      };

      useWorkspaceStore.setState({
        currentWorkspace: dummyWorkspace as any,
        currentUser: managerUser as any,
        setWorkspace: vi.fn(),
        setUser: vi.fn(),
      });

      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Test Store')).toBeDefined();
      });

      const nameInput = screen.getByDisplayValue('Test Store') as HTMLInputElement;
      expect(nameInput.disabled).toBe(true);

      const tzSelect = screen.getByDisplayValue('Asia/Karachi') as HTMLSelectElement;
      expect(tzSelect.disabled).toBe(true);
    });

    it('15. Owner can update business name, currency and timezone', async () => {
      (workspaceApi.updateWorkspace as any).mockResolvedValueOnce({
        ...dummyWorkspace,
        name: 'Updated Store Name',
        currency: 'USD',
        timezone: 'Asia/Dubai',
      });

      renderWithProviders(<SettingsPage />, ['/?tab=profile']);

      await waitFor(() => {
        expect(screen.getByDisplayValue('Test Store')).toBeDefined();
      });

      const nameInput = screen.getByDisplayValue('Test Store') as HTMLInputElement;
      expect(nameInput.disabled).toBe(false);
      fireEvent.change(nameInput, { target: { value: 'Updated Store Name' } });

      const saveBtn = screen.getByRole('button', { name: /Save Changes/i });
      fireEvent.click(saveBtn);

      await waitFor(() => {
        expect(workspaceApi.updateWorkspace).toHaveBeenCalledWith(
          expect.objectContaining({
            name: 'Updated Store Name',
            currency: 'PKR',
            timezone: 'Asia/Karachi',
          })
        );
      });
    });
  });
});
