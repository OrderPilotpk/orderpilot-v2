import { describe, it, expect, beforeEach, vi } from 'vitest';
import { authApi } from '../api/auth.api';
import { apiClient } from '../api/http';

describe('Real Authentication Flow', () => {
  let store: Record<string, string> = {};

  beforeEach(() => {
    store = {};
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => store[key] ?? null,
      setItem: (key: string, value: string) => {
        store[key] = value;
      },
      removeItem: (key: string) => {
        delete store[key];
      },
      clear: () => {
        store = {};
      },
    });
    vi.restoreAllMocks();
  });

  it('login stores token and business id in localStorage', async () => {
    const mockResponse = {
      data: {
        user: {
          id: 'user_123',
          name: 'Tariq Mehmood',
          email: 'owner@karachispice.com',
        },
        business: {
          id: 'biz_456',
          name: 'The Karachi Spice Grill',
          type: 'restaurant',
          currency: 'PKR',
          timezone: 'Asia/Karachi',
        },
        token: 'sanctum_mock_token_abc',
      },
    };

    // Mock global fetch
    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => mockResponse,
    } as any);

    const result = await authApi.login('owner@karachispice.com', 'Password123!');

    expect(result.token).toBe('sanctum_mock_token_abc');
    expect(result.user.name).toBe('Tariq Mehmood');
    expect(result.business?.id).toBe('biz_456');

    expect(localStorage.getItem('orderpilot_token')).toBeNull();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
    expect(localStorage.getItem('orderpilot_business_id')).toBe('biz_456');
    expect(authApi.isAuthenticated()).toBe(true);
  });

  it('deduplicates concurrent session checks to one /auth/me request', async () => {
    const response = {
      data: {
        user: { id: 'u1', name: 'Owner', email: 'owner@example.com' },
        businesses: [],
      },
    };
    let resolveRequest!: (value: unknown) => void;
    const pending = new Promise((resolve) => { resolveRequest = resolve; });
    const fetchMock = vi.fn().mockReturnValue(pending);
    global.fetch = fetchMock as any;

    const first = authApi.me();
    const second = authApi.me();
    expect(fetchMock).toHaveBeenCalledTimes(1);
    resolveRequest({ ok: true, json: async () => response });

    await expect(Promise.all([first, second])).resolves.toHaveLength(2);
  });

  it('authApi.me resolves user role from stored active business ID', async () => {
    localStorage.setItem('orderpilot_business_id', 'biz_2');

    const response = {
      data: {
        user: { id: 'u1', name: 'User', email: 'user@example.com' },
        businesses: [
          { id: 'biz_1', name: 'Biz 1', type: 'restaurant', role: 'owner', currency: 'PKR' },
          { id: 'biz_2', name: 'Biz 2', type: 'restaurant', role: 'staff', currency: 'PKR' },
        ],
      },
    };

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => response,
    } as any);

    const me = await authApi.me();
    expect(me.user.role).toBe('staff');
  });

  it('does not retry a failed login POST', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: false,
      status: 401,
      statusText: 'Unauthorized',
      json: async () => ({ message: 'Invalid credentials' }),
    });
    global.fetch = fetchMock as any;

    await expect(authApi.login('owner@example.com', 'wrong')).rejects.toThrow('Invalid credentials');
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('apiClient clears session and storage on terminal 403 error codes like TRIAL_EXPIRED', async () => {
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'biz_123');

    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 403,
      statusText: 'Forbidden',
      json: async () => ({
        error: {
          code: 'TRIAL_EXPIRED',
          message: 'Your 3-day trial period has expired.',
        },
      }),
    } as any);

    await expect(apiClient('/test-endpoint')).rejects.toThrow('Your 3-day trial period has expired.');

    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
  });

  it('logout removes token and business id from localStorage', async () => {
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'biz_to_remove');

    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: { message: 'Logged out' } }),
    } as any);

    await authApi.logout();

    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();
    expect(localStorage.getItem('orderpilot_token')).toBeNull();
    expect(localStorage.getItem('orderpilot_business_id')).toBeNull();
    expect(authApi.isAuthenticated()).toBe(false);
  });

  it('apiClient includes credentials and X-Business-Id header when authenticated', async () => {
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'biz_test_789');

    let capturedHeaders: Record<string, string> = {};
    let capturedCredentials = '';

    global.fetch = vi.fn().mockImplementation((_url: string, options: any) => {
      capturedHeaders = options.headers;
      capturedCredentials = options.credentials;
      return Promise.resolve({
        ok: true,
        json: async () => ({ data: { success: true } }),
      });
    });

    await apiClient('/test-endpoint');

    expect(capturedCredentials).toBe('include');
    expect(capturedHeaders['Authorization']).toBeUndefined();
    expect(capturedHeaders['X-Business-Id']).toBe('biz_test_789');
    expect(capturedHeaders['Accept']).toBe('application/json');
  });

  it('apiClient omits Authorization header when unauthenticated', async () => {
    localStorage.clear();

    let capturedHeaders: Record<string, string> = {};

    global.fetch = vi.fn().mockImplementation((_url: string, options: any) => {
      capturedHeaders = options.headers;
      return Promise.resolve({
        ok: true,
        json: async () => ({ data: { success: true } }),
      });
    });

    await apiClient('/test-endpoint');

    expect(capturedHeaders['Authorization']).toBeUndefined();
    expect(capturedHeaders['X-Business-Id']).toBeUndefined();
  });
});
