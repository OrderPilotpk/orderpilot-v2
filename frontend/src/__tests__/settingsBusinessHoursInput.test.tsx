// @vitest-environment jsdom
import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, act } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Routes, Route } from 'react-router-dom';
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

const workspace = {
  id: 'biz_hours',
  name: 'White Meat',
  slug: 'white-meat',
  vertical: 'restaurant',
  phone: '+923001234567',
  whatsappPhone: '+923001234567',
  email: 'test@example.com',
  address: 'Main Street',
  city: 'Hyderabad',
  area: 'Latifabad',
  description: 'Fresh chicken',
  // What the backend returns: the display text and the same times as HH:MM.
  openingTime: '12:00 PM',
  closingTime: '3:00 AM',
  openingTime24h: '12:00',
  closingTime24h: '03:00',
  deliveryFee: 250,
  minOrder: 500,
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

function renderSettings() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/']}>
        <Routes>
          <Route path="/" element={<SettingsPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  );
}

const timeInputs = () => Array.from(document.querySelectorAll('input[type="time"]')) as HTMLInputElement[];

describe('Business Profile opening and closing time', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.setState({
      currentWorkspace: workspace as any,
      currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
      setWorkspace: (updated: any) =>
        useWorkspaceStore.setState((state) => ({ currentWorkspace: { ...state.currentWorkspace, ...updated } })),
      setUser: vi.fn(),
    });
    (workspaceApi.getWorkspace as any).mockResolvedValue(workspace);
    (workspaceApi.updateWorkspace as any).mockResolvedValue(workspace);
    (workspaceApi.getTableOrderingSettings as any).mockResolvedValue({ enabled: false, tables: [] });
    (workspaceApi.getStorefrontDomain as any).mockResolvedValue({ domain: null });
  });

  afterEach(() => cleanup());

  it('shows the saved times inside the time boxes instead of --:--', async () => {
    renderSettings();
    await waitFor(() => expect(timeInputs()).toHaveLength(2));

    expect(timeInputs()[0].value).toBe('12:00');
    expect(timeInputs()[1].value).toBe('03:00');
  });

  it('sends the edited times when Save Changes is clicked', async () => {
    renderSettings();
    await waitFor(() => expect(timeInputs()).toHaveLength(2));

    fireEvent.change(timeInputs()[0], { target: { value: '09:30' } });
    fireEvent.change(timeInputs()[1], { target: { value: '23:15' } });
    fireEvent.click(screen.getByRole('button', { name: /Save Changes/i }));

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    const payload = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
    expect(payload.openingTime).toBe('09:30');
    expect(payload.closingTime).toBe('23:15');
  });
});
