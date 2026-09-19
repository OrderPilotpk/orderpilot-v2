import { describe, it, expect, beforeEach, vi } from 'vitest';
import { useWorkspaceStore } from '../store/workspace.store';
import { workspaceApi } from '../api/workspace.api';

describe('P0-9: Workspace Bootstrap Gate & State Convergence Regression Tests', () => {
  let mockStorage: Record<string, string> = {};

  beforeEach(() => {
    mockStorage = {
      orderpilot_token: 'mock_token',
      orderpilot_business_id: 'mock_biz_id',
    };

    vi.stubGlobal('localStorage', {
      getItem: (key: string) => mockStorage[key] ?? null,
      setItem: (key: string, value: string) => {
        mockStorage[key] = value;
      },
      removeItem: (key: string) => {
        delete mockStorage[key];
      },
      clear: () => {
        mockStorage = {};
      },
    });

    useWorkspaceStore.getState().clearWorkspace();
    vi.restoreAllMocks();
  });

  it('1. Before /workspace resolves: workspaceStatus is not ready and no tenant facts are fabricated', () => {
    const { workspaceStatus, currentWorkspace } = useWorkspaceStore.getState();

    expect(workspaceStatus).toBe('loading');
    expect(currentWorkspace.name).toBe('');
    expect(currentWorkspace.vertical).toBe('');
    expect(currentWorkspace.openingTime ?? '').toBe('');
    expect(currentWorkspace.closingTime ?? '').toBe('');
    expect(currentWorkspace.city).toBe('');
    expect(currentWorkspace.area).toBe('');
    expect(currentWorkspace.deliveryFee).toBeNull();
    expect(currentWorkspace.minOrder).toBeNull();
    expect(currentWorkspace.plan ?? null).toBeNull();
    expect(currentWorkspace.aiEffectiveEnabled ?? false).toBe(false);
  });

  it('2. Guaranteed absence of fake defaults (Hyderabad, Latifabad, 150, 500, 10:00, 22:00, COD=true, AI=true)', () => {
    const { currentWorkspace } = useWorkspaceStore.getState();

    expect(currentWorkspace.city).not.toBe('Hyderabad');
    expect(currentWorkspace.area).not.toBe('Latifabad');
    expect(currentWorkspace.deliveryFee).not.toBe(150);
    expect(currentWorkspace.minOrder).not.toBe(500);
    expect(currentWorkspace.openingTime).not.toBe('10:00');
    expect(currentWorkspace.closingTime).not.toBe('22:00');
    expect(currentWorkspace.openingTime).not.toBe('09:00');
    expect(currentWorkspace.paymentSettings?.cod_enabled ?? false).toBe(false);
    expect(currentWorkspace.aiActive ?? false).toBe(false);
    expect(currentWorkspace.aiEffectiveEnabled ?? false).toBe(false);
  });

  it('3. Once /workspace API resolves: exact backend values appear and workspaceStatus becomes ready', async () => {
    const mockBackendResponse = {
      data: {
        id: 'biz_real_123',
        name: 'The Real Biryani Joint',
        slug: 'real-biryani-joint',
        vertical: 'restaurant',
        role: 'owner',
        currency: 'PKR',
        timezone: 'Asia/Karachi',
        address: 'Main Blvd, Block 4',
        city: 'Karachi',
        area: 'Clifton',
        opening_time: '12:00 PM',
        closing_time: '12:00 AM',
        delivery_fee: 250,
        min_order: 1200,
        plan: 'Pro',
        ai_requested_active: true,
        ai_entitled: true,
        ai_effective_enabled: true,
        ai_disabled_reason: null,
        capabilities: ['menu', 'orders'],
        payment_settings: {
          cod_enabled: true,
        },
      },
    };

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => mockBackendResponse,
    } as any);

    const workspace = await workspaceApi.getWorkspace();
    useWorkspaceStore.getState().setWorkspace(workspace);
    useWorkspaceStore.getState().setWorkspaceStatus('ready');

    const state = useWorkspaceStore.getState();
    expect(state.workspaceStatus).toBe('ready');
    expect(state.currentWorkspace.name).toBe('The Real Biryani Joint');
    expect(state.currentWorkspace.vertical).toBe('restaurant');
    expect(state.currentWorkspace.city).toBe('Karachi');
    expect(state.currentWorkspace.area).toBe('Clifton');
    expect(state.currentWorkspace.openingTime).toBe('12:00 PM');
    expect(state.currentWorkspace.closingTime).toBe('12:00 AM');
    expect(state.currentWorkspace.deliveryFee).toBe(250);
    expect(state.currentWorkspace.minOrder).toBe(1200);
    expect(state.currentWorkspace.plan).toBe('Pro');
    expect(state.currentWorkspace.aiRequestedActive).toBe(true);
    expect(state.currentWorkspace.aiEntitled).toBe(true);
    expect(state.currentWorkspace.aiEffectiveEnabled).toBe(true);
    expect(state.currentWorkspace.aiDisabledReason).toBeNull();
  });

  it('4. API error: error state appears and no fake tenant values are fabricated', () => {
    const errorMsg = 'Failed to fetch workspace from server';
    useWorkspaceStore.getState().setWorkspaceStatus('error', errorMsg);

    const state = useWorkspaceStore.getState();
    expect(state.workspaceStatus).toBe('error');
    expect(state.workspaceError).toBe(errorMsg);
    expect(state.currentWorkspace.name).toBe('');
    expect(state.currentWorkspace.vertical).toBe('');
    expect(state.currentWorkspace.city).toBe('');
    expect(state.currentWorkspace.openingTime ?? '').toBe('');
  });

  it('5. Business switch: previous tenant workspace clears immediately and status returns to loading', () => {
    // Populate with Tenant A data
    useWorkspaceStore.getState().setWorkspace({
      id: 'biz_a',
      name: 'Tenant A Bistro',
      vertical: 'restaurant',
      role: 'owner',
      city: 'Islamabad',
    } as any);
    useWorkspaceStore.getState().setWorkspaceStatus('ready');

    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('Tenant A Bistro');
    expect(useWorkspaceStore.getState().workspaceStatus).toBe('ready');

    // Perform business switch
    useWorkspaceStore.getState().clearWorkspace();

    const switchedState = useWorkspaceStore.getState();
    expect(switchedState.workspaceStatus).toBe('loading');
    expect(switchedState.currentWorkspace.name).toBe('');
    expect(switchedState.currentWorkspace.city).toBe('');
    expect(switchedState.currentWorkspace.id).toBe('');
  });

  it('6. AI Contract: plan=null with ai_requested_active=true results in ai_effective_enabled=false', async () => {
    const mockUnentitledResponse = {
      data: {
        id: 'biz_unentitled_123',
        name: 'Starter Cafe',
        vertical: 'restaurant',
        role: 'owner',
        plan: null,
        ai_requested_active: true,
        ai_entitled: false,
        ai_effective_enabled: false,
        ai_disabled_reason: 'PLAN_NOT_CONFIGURED',
        payment_settings: {},
      },
    };

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => mockUnentitledResponse,
    } as any);

    const workspace = await workspaceApi.getWorkspace();
    useWorkspaceStore.getState().setWorkspace(workspace);

    const state = useWorkspaceStore.getState();
    expect(state.currentWorkspace.plan).toBeNull();
    expect(state.currentWorkspace.aiRequestedActive).toBe(true);
    expect(state.currentWorkspace.aiEntitled).toBe(false);
    expect(state.currentWorkspace.aiEffectiveEnabled).toBe(false);
    expect(state.currentWorkspace.aiDisabledReason).toBe('PLAN_NOT_CONFIGURED');
  });

  it('7. Failure must remain failure: failed save API does not update workspace store or fabricate success', async () => {
    // Current valid state
    useWorkspaceStore.getState().setWorkspace({
      id: 'biz_stable',
      name: 'Original Stable Business',
      vertical: 'restaurant',
      deliveryFee: 100,
    } as any);

    // Simulated failing update
    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 500,
      json: async () => ({ error: { message: 'Internal Server Error' } }),
    } as any);

    let errorCaught = false;
    try {
      await workspaceApi.updateWorkspace({ deliveryFee: 999 } as any);
    } catch {
      errorCaught = true;
    }

    expect(errorCaught).toBe(true);
    // Store must remain untouched with original value
    expect(useWorkspaceStore.getState().currentWorkspace.deliveryFee).toBe(100);
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('Original Stable Business');
  });
});
