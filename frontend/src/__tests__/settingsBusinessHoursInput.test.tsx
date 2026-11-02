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
  hours: [
    { day_of_week: 1, open_time: '12:00:00', close_time: '03:00:00', is_closed: false },
    { day_of_week: 2, open_time: '12:00:00', close_time: '03:00:00', is_closed: false },
    { day_of_week: 3, open_time: '12:00:00', close_time: '03:00:00', is_closed: false },
    { day_of_week: 4, open_time: '12:00:00', close_time: '03:00:00', is_closed: false },
    { day_of_week: 5, open_time: '12:00:00', close_time: '03:00:00', is_closed: true },
    { day_of_week: 6, open_time: '12:00:00', close_time: '03:00:00', is_closed: false },
    { day_of_week: 0, open_time: '14:00:00', close_time: '23:00:00', is_closed: false },
  ],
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

const timeBox = (label: string) => screen.getByLabelText(label) as HTMLInputElement;
const saveButton = () => screen.getByRole('button', { name: /Save Changes/i });

describe('Business Profile weekly opening hours', () => {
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

  it('shows every day with its own saved times, a closed day as closed', async () => {
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    expect(timeBox('Monday opening time').value).toBe('12:00');
    expect(timeBox('Monday closing time').value).toBe('03:00');
    expect(timeBox('Sunday opening time').value).toBe('14:00');
    expect(timeBox('Sunday closing time').value).toBe('23:00');
    expect(screen.queryByLabelText('Friday opening time')).toBeNull();
    expect((screen.getByRole('switch', { name: 'Open on Friday' }) as HTMLElement).getAttribute('aria-checked')).toBe('false');
    expect((screen.getByRole('switch', { name: 'Open on Monday' }) as HTMLElement).getAttribute('aria-checked')).toBe('true');
  });

  it('can switch a closed day back on and change its times, and sends the whole week', async () => {
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    fireEvent.click(screen.getByRole('switch', { name: 'Open on Friday' }));
    fireEvent.change(timeBox('Friday opening time'), { target: { value: '15:30' } });
    fireEvent.change(timeBox('Friday closing time'), { target: { value: '23:45' } });
    fireEvent.click(saveButton());

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    const payload = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
    expect(payload.hours).toHaveLength(7);
    expect(payload.hours.find((d: any) => d.day_of_week === 5)).toEqual({ day_of_week: 5, open_time: '15:30:00', close_time: '23:45:00', is_closed: false });
    expect(payload.hours.find((d: any) => d.day_of_week === 0)).toMatchObject({ open_time: '14:00:00', is_closed: false });
    expect(payload.openingTime).toBeUndefined();
    expect(payload.closingTime).toBeUndefined();
  });

  it('can close a day', async () => {
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    fireEvent.click(screen.getByRole('switch', { name: 'Open on Sunday' }));
    fireEvent.click(saveButton());

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    const payload = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
    expect(payload.hours.find((d: any) => d.day_of_week === 0).is_closed).toBe(true);
  });

  it('does not send hours when only another field was edited', async () => {
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    fireEvent.change(screen.getByDisplayValue('Fresh chicken'), { target: { value: 'Fresh chicken and fish' } });
    fireEvent.click(saveButton());

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    const payload = (workspaceApi.updateWorkspace as any).mock.calls[0][0];
    expect(payload.hours).toBeUndefined();
    expect(payload.description).toBe('Fresh chicken and fish');
  });

  it('refuses to save a week with every day closed', async () => {
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    for (const day of ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Saturday', 'Sunday']) {
      fireEvent.click(screen.getByRole('switch', { name: `Open on ${day}` }));
    }
    fireEvent.click(saveButton());

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(expect.stringMatching(/at least one day/i)));
    expect(workspaceApi.updateWorkspace).not.toHaveBeenCalled();
  });

  it('tells a new restaurant that its hours are only the starting default, until it saves its own', async () => {
    const starting = { ...workspace, hoursAreDefault: true };
    useWorkspaceStore.setState({ currentWorkspace: starting as any });
    (workspaceApi.getWorkspace as any).mockResolvedValue(starting);
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    expect(screen.getByText(/These are the starting hours/i)).toBeTruthy();

    fireEvent.click(screen.getByRole('switch', { name: 'Open on Sunday' }));
    expect(screen.queryByText(/These are the starting hours/i)).toBeNull();
  });

  it('shows no starting-hours note once the owner has set the hours', async () => {
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    expect(screen.queryByText(/These are the starting hours/i)).toBeNull();
  });

  it('tells the owner when hours were never set, without inventing them on save', async () => {
    const unset = { ...workspace, hours: [], openingTime24h: null, closingTime24h: null, openingTime: null, closingTime: null };
    useWorkspaceStore.setState({ currentWorkspace: unset as any });
    (workspaceApi.getWorkspace as any).mockResolvedValue(unset);
    renderSettings();
    await screen.findByTestId('weekly-hours-editor');

    expect(screen.getByText(/Opening hours are not set yet/i)).toBeTruthy();
    fireEvent.change(screen.getByDisplayValue('Fresh chicken'), { target: { value: 'Fresh chicken and fish' } });
    fireEvent.click(saveButton());

    await waitFor(() => expect(workspaceApi.updateWorkspace).toHaveBeenCalled());
    expect((workspaceApi.updateWorkspace as any).mock.calls[0][0].hours).toBeUndefined();
  });
});
