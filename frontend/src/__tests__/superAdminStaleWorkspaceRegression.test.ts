import { describe, it, expect, beforeEach, vi } from 'vitest';
import { authApi } from '../api/auth.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { apiClient } from '../api/http';

describe('Super Admin Stale Workspace & Impersonation Context Regression Tests', () => {
  let mockStorage: Record<string, string> = {};

  beforeEach(() => {
    mockStorage = {};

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

    useWorkspaceStore.getState().clearAuth();
    vi.restoreAllMocks();
  });

  it('Test A: Stale business ID in localStorage is removed when Super Admin logs in, preventing tenant workspace calls', async () => {
    // 1. Pre-condition: localStorage contains an old business ID from a previous session
    localStorage.setItem('orderpilot_business_id', 'old_stale_biz_999');

    // 2. Mock Super Admin login response (backend returns superadmin user without a tenant business)
    const mockLoginResponse = {
      data: {
        user: {
          id: 'admin_1',
          name: 'Super Admin',
          email: 'admin@orderpilot.pk',
          is_superadmin: true,
        },
        business: null,
        token: 'superadmin_jwt_token',
      },
    };

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => mockLoginResponse,
    } as any);

    const loginResult = (await authApi.login('admin@orderpilot.pk', 'AdminPass123!')) as Awaited<ReturnType<typeof authApi.finishLogin>>;

    // Verification:
    expect(loginResult.user.is_superadmin).toBe(true);
    expect(localStorage.getItem('orderpilot_token')).toBeNull();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
    // Stale business ID must be purged
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBeNull();
  });

  it('Test B: Normal restaurant owner login stores returned business ID and allows normal workspace loading', async () => {
    const mockLoginResponse = {
      data: {
        user: {
          id: 'user_owner_1',
          name: 'Resto Owner',
          email: 'owner@karachibiryani.pk',
          is_superadmin: false,
        },
        business: {
          id: 'biz_biryani_123',
          name: 'Karachi Biryani House',
          type: 'restaurant',
          currency: 'PKR',
          timezone: 'Asia/Karachi',
        },
        token: 'owner_jwt_token',
      },
    };

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => mockLoginResponse,
    } as any);

    const loginResult = (await authApi.login('owner@karachibiryani.pk', 'OwnerPass123!')) as Awaited<ReturnType<typeof authApi.finishLogin>>;

    expect(loginResult.user.is_superadmin).toBe(false);
    expect(localStorage.getItem('orderpilot_token')).toBeNull();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
    expect(localStorage.getItem('orderpilot_business_id')).toBe('biz_biryani_123');
  });

  it('Test C: Intentional Super Admin store impersonation retains business ID and enables workspace headers', async () => {
    // 1. Super Admin initiates impersonation
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'impersonated_biz_777');
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    localStorage.setItem('orderpilot_impersonated_business_name', 'Target Impersonated Store');

    // 2. Make an API request via apiClient
    let capturedHeaders: Record<string, string> = {};
    global.fetch = vi.fn().mockImplementation((_url: string, options: any) => {
      capturedHeaders = options.headers;
      return Promise.resolve({
        ok: true,
        json: async () => ({ data: { id: 'impersonated_biz_777', name: 'Target Impersonated Store', vertical: 'restaurant' } }),
      });
    });

    await apiClient('/workspace');

    // Verification: X-Business-Id is passed for intentional impersonation
    expect(capturedHeaders['Authorization']).toBeUndefined();
    expect(capturedHeaders['X-Business-Id']).toBe('impersonated_biz_777');
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBe('true');
  });

  it('Test D: Logout and clearAuth remove token, business ID, and all impersonation state', async () => {
    // Set active auth & impersonation state
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'active_biz_id');
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    localStorage.setItem('orderpilot_impersonated_business_name', 'Impersonated Name');

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: { message: 'Successfully logged out' } }),
    } as any);

    // Perform API logout
    await authApi.logout();

    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();
    expect(localStorage.getItem('orderpilot_token')).toBeNull();
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonated_business_name')).toBeNull();

    // Set state again and test clearAuth() store helper
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'active_biz_id_2');
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    localStorage.setItem('orderpilot_impersonated_business_name', 'Impersonated Name 2');

    useWorkspaceStore.getState().clearAuth();

    expect(localStorage.getItem('orderpilot_token')).toBeNull();
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonating_from_admin')).toBeNull();
    expect(localStorage.getItem('orderpilot_impersonated_business_name')).toBeNull();
    expect(useWorkspaceStore.getState().workspaceStatus).toBe('idle');
  });
});
