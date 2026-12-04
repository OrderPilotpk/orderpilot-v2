// @vitest-environment jsdom
import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { workspaceApi } from '../api/workspace.api';
import { SettingsPage } from '../features/settings/SettingsPage';
import { KnowledgePage } from '../features/knowledge/KnowledgePage';
import { DeliveryZonesManager } from '../features/settings/components/DeliveryZonesManager';
import { PremiumFeatureGuard } from '../components/shared/PremiumFeatureGuard';
import { useWorkspaceStore } from '../store/workspace.store';
import { useKnowledge } from '../hooks/useKnowledge';
import type { AccessStatus } from '../types';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: { getWorkspace: vi.fn(), updateWorkspace: vi.fn(), getTableOrderingSettings: vi.fn(), getStorefrontDomain: vi.fn() },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { features: { baileys_gateway: true, meta_cloud_api: true } },
    connect: vi.fn(), reconnect: vi.fn(), disconnect: vi.fn(),
    isConnecting: false, isReconnecting: false, isDisconnecting: false, errorMessage: null,
  }),
}));
vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({ isConnecting: false, error: null, launchSignup: vi.fn(), switchToBaileys: vi.fn(), revokeMetaSession: vi.fn() }),
}));
vi.mock('../hooks/useKnowledge', () => ({ useKnowledge: vi.fn() }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});

const knowledgeHook = vi.mocked(useKnowledge);
const update = vi.mocked(workspaceApi.updateWorkspace);

const zone = (id: string, name: string, fee = 150, min: number | null = 500) => ({ id, name, fee, min_order: min, keywords: [name.toLowerCase()] });

const base = {
  id: 'a', name: 'Hub A', slug: 'hub-a', vertical: 'restaurant', phone: '+923001234567', whatsappPhone: '+923001234567', email: 'a@x.pk',
  address: 'Main', city: 'Hyderabad', area: 'Latifabad', description: 'd', deliveryFee: 100, minOrder: 300,
  deliveryZones: [zone('z1', 'Qasimabad'), zone('z2', 'Latifabad', 120, null)],
  paymentSettings: {
    cod_enabled: true, jazzcash: { enabled: false, account_title: '', account_number: '' }, easypaisa: { enabled: false, account_title: '', account_number: '' },
    bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' }, instructions: '', default_payment_method: 'cod',
  },
};

const expiredUnfunded: AccessStatus = {
  billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient',
  new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED',
};

function open(role: string, workspace: Record<string, unknown>, features: Record<string, boolean>, access: AccessStatus | undefined = expiredUnfunded) {
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id: String(workspace.id), role, access }]);
  s.setWorkspace({ ...workspace, features } as any);
  s.setUser({ role: role as any });
}

const STARTER = { analytics: false, knowledge_faqs: false, broadcast: false };
const ALL = { analytics: true, knowledge_faqs: true, broadcast: false };

function wrap(ui: React.ReactElement, entry = '/') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[entry]}><Routes><Route path="/" element={ui} /></Routes></MemoryRouter></QueryClientProvider>);
}

const savedZones = () => (update.mock.calls.at(-1)![0] as any).deliveryZones as Array<Record<string, any>>;

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  knowledgeHook.mockImplementation(() => { throw new Error('Knowledge must not be used by the operational zone editor'); });
  vi.mocked(workspaceApi.getWorkspace).mockResolvedValue(base as any);
  vi.mocked(workspaceApi.getTableOrderingSettings).mockResolvedValue({ enabled: false, tables: [] } as any);
  vi.mocked(workspaceApi.getStorefrontDomain).mockResolvedValue({ domain: null } as any);
  update.mockImplementation(async (patch: any) => ({ ...useWorkspaceStore.getState().currentWorkspace, ...patch }) as any);
  global.fetch = vi.fn().mockRejectedValue(new Error('no network call expected')) as any;
});
afterEach(cleanup);

describe('delivery zones from Settings, whatever the plan or wallet', () => {
  it('a Starter-plan owner sees the zones in Settings → Business Profile and can add, edit and delete them', async () => {
    open('owner', base, STARTER);
    wrap(<SettingsPage />);

    expect(await screen.findByText(/Delivery zones and area rates \(2\)/)).toBeTruthy();
    expect(screen.getByText('Qasimabad')).toBeTruthy();

    // add
    fireEvent.click(screen.getByText('Add Delivery Zone'));
    fireEvent.change(screen.getByPlaceholderText(/Qasimabad & Wadhu Wah/), { target: { value: 'Hirabad' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. qasimabad, wadhu wah, nasim nagar, citizen colony'), { target: { value: 'Hirabad, Heerabad' } });
    fireEvent.change(screen.getByPlaceholderText('150'), { target: { value: '200' } });
    fireEvent.change(screen.getByPlaceholderText('700 (Optional)'), { target: { value: '800' } });
    fireEvent.click(screen.getByText('Save Zone'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(1));
    expect(savedZones()).toHaveLength(3);
    expect(savedZones()[2]).toMatchObject({ name: 'Hirabad', fee: 200, min_order: 800, keywords: ['hirabad', 'heerabad'] });
    expect(savedZones()[2].id).toBeTruthy();

    // edit (keeps the id, changes the charge)
    await screen.findByText('Hirabad');
    fireEvent.click(screen.getAllByText('Edit')[0]);
    fireEvent.change(screen.getByPlaceholderText('150'), { target: { value: '175' } });
    fireEvent.click(screen.getByText('Save Zone'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(2));
    expect(savedZones()[0]).toMatchObject({ id: 'z1', name: 'Qasimabad', fee: 175 });
    expect(savedZones()).toHaveLength(3);

    // delete
    fireEvent.click(screen.getAllByText('Remove')[1]);
    fireEvent.click(await screen.findByText('Delete Zone'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(3));
    expect(savedZones().map((z) => z.id)).not.toContain('z2');
    expect(savedZones()).toHaveLength(2);
  });

  it('an expired prepaid owner with insufficient funds can change a zone charge, using only the workspace API', async () => {
    open('owner', base, STARTER, expiredUnfunded);
    wrap(<DeliveryZonesManager />);

    fireEvent.click((await screen.findAllByText('Edit'))[1]);
    fireEvent.change(screen.getByPlaceholderText('150'), { target: { value: '90' } });
    fireEvent.click(screen.getByText('Save Zone'));

    await waitFor(() => expect(update).toHaveBeenCalledTimes(1));
    expect(Object.keys(update.mock.calls[0][0])).toEqual(['deliveryZones']);
    expect(savedZones()[1]).toMatchObject({ id: 'z2', fee: 90 });
    expect(knowledgeHook).not.toHaveBeenCalled();
    expect(global.fetch).not.toHaveBeenCalled(); // no /knowledge/* request
  });

  it('validation is unchanged: a name and a non-negative fee are required', async () => {
    open('owner', base, STARTER);
    wrap(<DeliveryZonesManager />);
    fireEvent.click(await screen.findByText('Add Delivery Zone'));
    fireEvent.change(screen.getByPlaceholderText(/Qasimabad & Wadhu Wah/), { target: { value: 'No fee zone' } });
    fireEvent.click(screen.getByText('Save Zone'));
    expect(update).not.toHaveBeenCalled();
  });

  it('an operator sees the zones read-only and cannot add, edit or delete them', async () => {
    open('operator', base, STARTER);
    wrap(<DeliveryZonesManager />);
    expect(await screen.findByText('Qasimabad')).toBeTruthy();
    expect(screen.queryByText('Add Delivery Zone')).toBeNull();
    for (const button of [...screen.getAllByText('Edit'), ...screen.getAllByText('Remove')]) {
      expect((button.closest('button') as HTMLButtonElement).disabled).toBe(true);
    }
    fireEvent.click(screen.getAllByText('Remove')[0]);
    expect(update).not.toHaveBeenCalled();
  });

  it('other verticals do not get a restaurant zone editor', () => {
    open('owner', { ...base, vertical: 'salon' }, STARTER);
    wrap(<DeliveryZonesManager />);
    expect(screen.queryByText(/Delivery Zones/)).toBeNull();
  });
});

describe('Knowledge stays premium', () => {
  it('is locked without the entitlement and never mounts the Knowledge page', () => {
    open('owner', base, STARTER);
    wrap(<PremiumFeatureGuard feature="knowledge_faqs"><KnowledgePage /></PremiumFeatureGuard>);
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('not_entitled');
    expect(knowledgeHook).not.toHaveBeenCalled();
    expect(screen.queryByText(/Delivery Zones/)).toBeNull();
  });

  it('is open with an empty wallet after the trial: the wallet does not lock Knowledge', () => {
    open('owner', base, ALL, expiredUnfunded);
    wrap(<PremiumFeatureGuard feature="knowledge_faqs"><div>knowledge page</div></PremiumFeatureGuard>);
    expect(screen.getByText('knowledge page')).toBeTruthy();
    expect(screen.queryByTestId('premium-locked')).toBeNull();
    expect(screen.queryByText(/Premium access is paused/)).toBeNull();
  });

  it('keeps working for an entitled restaurant: knowledge hooks run, and the zone editor is not repeated here (it lives in Settings)', async () => {
    knowledgeHook.mockImplementation(() => ({
      faqs: [], createFAQ: vi.fn(), updateFAQ: vi.fn(), deleteFAQ: vi.fn(), sources: [], syncWebsite: vi.fn(), isSyncingWebsite: false,
      resyncSource: vi.fn(), deleteSource: vi.fn(), faqsError: null, sourcesError: null, isLoadingFaqs: false, isLoadingSources: false,
    }) as any);
    const funded: AccessStatus = { ...expiredUnfunded, wallet_state: 'sufficient', paid_features_restricted: false, reason_code: 'PREPAID_FUNDED' };
    open('owner', base, ALL, funded);
    wrap(<PremiumFeatureGuard feature="knowledge_faqs"><KnowledgePage /></PremiumFeatureGuard>);

    expect(await screen.findByRole('heading', { name: 'Knowledge' })).toBeTruthy();
    expect(knowledgeHook).toHaveBeenCalled();
    expect(screen.queryByText(/Delivery zones and area rates/)).toBeNull();
  });
});

describe('restaurant switching', () => {
  it('shows only the open restaurant\'s zones and drops any open form on a switch', async () => {
    open('owner', base, STARTER);
    wrap(<DeliveryZonesManager />);
    fireEvent.click((await screen.findAllByText('Edit'))[0]);
    expect(screen.getByDisplayValue('Qasimabad')).toBeTruthy(); // A's form is open

    act(() => {
      const s = useWorkspaceStore.getState();
      s.setBusinesses([{ id: 'a', role: 'owner' }, { id: 'b', role: 'owner' }]);
      s.setWorkspace({ ...base, id: 'b', name: 'Hub B', deliveryZones: [zone('y1', 'Gulshan', 80, null)], features: STARTER } as any);
    });

    expect(screen.getByText('Gulshan')).toBeTruthy();
    expect(screen.queryByText('Qasimabad')).toBeNull();
    expect(screen.queryByDisplayValue('Qasimabad')).toBeNull(); // the form for A is gone
    expect(screen.getByText(/Delivery zones and area rates \(1\)/)).toBeTruthy();
  });

  it('a save that finishes after switching never overwrites the other restaurant\'s workspace', async () => {
    open('owner', base, STARTER);
    let finish: (v: any) => void = () => undefined;
    update.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    wrap(<DeliveryZonesManager />);

    fireEvent.click((await screen.findAllByText('Edit'))[0]);
    fireEvent.change(screen.getByPlaceholderText('150'), { target: { value: '999' } });
    fireEvent.click(screen.getByText('Save Zone'));
    await waitFor(() => expect(update).toHaveBeenCalledTimes(1));

    act(() => {
      useWorkspaceStore.getState().setWorkspace({ ...base, id: 'b', name: 'Hub B', deliveryZones: [zone('y1', 'Gulshan', 80, null)], features: STARTER } as any);
    });
    await act(async () => { finish({ ...base, deliveryZones: [zone('z1', 'Qasimabad', 999)] }); });

    const current = useWorkspaceStore.getState().currentWorkspace;
    expect(current.id).toBe('b');
    expect(current.deliveryZones?.map((z) => z.id)).toEqual(['y1']);
  });
});
