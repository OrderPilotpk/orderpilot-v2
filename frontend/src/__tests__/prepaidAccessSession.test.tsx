// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { ApiError, apiBlob, apiClient } from '../api/http';
import { authApi } from '../api/auth.api';
import { workspaceApi } from '../api/workspace.api';
import { AuthGuard } from '../components/layout/AuthGuard';
import { selectCurrentAccess, useWorkspaceStore } from '../store/workspace.store';
import type { AccessStatus } from '../types';

vi.mock('../api/workspace.api', () => ({ workspaceApi: { getWorkspace: vi.fn() } }));

const prepaidExpired: AccessStatus = {
  billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient',
  new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED',
};

function failWith(status: number, code: string, message = 'Denied') {
  global.fetch = vi.fn().mockResolvedValue({ ok: false, status, statusText: 'x', json: async () => ({ error: { code, message } }) } as any);
}

describe('an expired trial no longer logs anyone out by itself', () => {
  beforeEach(() => {
    localStorage.clear();
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'biz-1');
  });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('apiClient keeps the session on TRIAL_EXPIRED but still surfaces the error', async () => {
    failWith(403, 'TRIAL_EXPIRED', 'Trial ended');
    await expect(apiClient('/billing/wallet')).rejects.toMatchObject({ status: 403, code: 'TRIAL_EXPIRED' });
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
    expect(localStorage.getItem('orderpilot_business_id')).toBe('biz-1');
  });

  it('apiBlob keeps the session on TRIAL_EXPIRED', async () => {
    failWith(403, 'TRIAL_EXPIRED');
    await expect(apiBlob('/billing/wallet/topups/x/proof')).rejects.toMatchObject({ code: 'TRIAL_EXPIRED' });
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
  });

  it('a genuine 401 and other terminal security codes still clear the session', async () => {
    failWith(401, 'UNAUTHENTICATED');
    await expect(apiClient('/auth/me')).rejects.toBeInstanceOf(ApiError);
    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();

    localStorage.setItem('orderpilot_session_active', 'true');
    failWith(403, 'BUSINESS_SUSPENDED');
    await expect(apiClient('/workspace')).rejects.toBeInstanceOf(ApiError);
    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();

    localStorage.setItem('orderpilot_session_active', 'true');
    failWith(403, 'FORBIDDEN_WORKSPACE');
    await expect(apiBlob('/x')).rejects.toBeInstanceOf(ApiError);
    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();
  });

  it('an impersonating SuperAdmin session is never cleared by an API error', async () => {
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    failWith(401, 'UNAUTHENTICATED');
    await expect(apiClient('/workspace')).rejects.toBeInstanceOf(ApiError);
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
  });

  function renderGuard() {
    return render(
      <MemoryRouter initialEntries={['/app']}>
        <Routes>
          <Route path="/login" element={<div>login page</div>} />
          <Route element={<AuthGuard />}><Route path="/app" element={<div>dashboard</div>} /></Route>
        </Routes>
      </MemoryRouter>,
    );
  }

  const me = (businesses: any[]) => ({
    user: { id: 'u1', name: 'Owner', email: 'o@x.pk', role: 'owner', avatarUrl: '', is_superadmin: false, two_factor_setup_required: false },
    businesses,
  });

  it('AuthGuard lets an expired prepaid owner in and records the access of that restaurant', async () => {
    useWorkspaceStore.getState().clearAuth();
    localStorage.setItem('orderpilot_session_active', 'true');
    vi.spyOn(authApi, 'me').mockResolvedValue(me([{ id: 'biz-1', name: 'Hub', type: 'restaurant', role: 'owner', currency: 'PKR', access: prepaidExpired }]) as any);
    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue({ id: 'biz-1', name: 'Hub', vertical: 'restaurant', features: {} } as any);

    renderGuard();

    expect(await screen.findByText('dashboard')).toBeTruthy();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
    expect(selectCurrentAccess(useWorkspaceStore.getState())).toEqual(prepaidExpired);
  });

  it('a weekly restaurant locked out by TRIAL_EXPIRED sees a recoverable error with retry and sign out, and is not logged out', async () => {
    useWorkspaceStore.getState().clearAuth();
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'biz-weekly');
    vi.spyOn(authApi, 'me').mockResolvedValue(me([]) as any);
    vi.mocked(workspaceApi.getWorkspace).mockRejectedValue(new ApiError('Your free trial has expired.', 403, 'TRIAL_EXPIRED'));

    renderGuard();

    expect(await screen.findByText('Your free trial has expired.')).toBeTruthy();
    expect(screen.getByText('Retry')).toBeTruthy();
    expect(screen.getByText('Sign Out')).toBeTruthy();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
    expect(authApi.me).toHaveBeenCalledTimes(1); // no automatic retry loop
  });

  it('AuthGuard still signs out on a genuine 401', async () => {
    useWorkspaceStore.getState().clearAuth();
    localStorage.setItem('orderpilot_session_active', 'true');
    vi.spyOn(authApi, 'me').mockRejectedValue(new ApiError('Unauthenticated', 401, 'UNAUTHENTICATED'));

    renderGuard();

    await waitFor(() => expect(screen.getByText('login page')).toBeTruthy());
    expect(localStorage.getItem('orderpilot_session_active')).toBeNull();
  });
});

describe('the access status is tied to its restaurant', () => {
  beforeEach(() => useWorkspaceStore.getState().clearAuth());

  it('reads the status of the open restaurant only, and never invents one', () => {
    const { setBusinesses, setWorkspace } = useWorkspaceStore.getState();
    setBusinesses([
      { id: 'a', role: 'owner', access: prepaidExpired },
      { id: 'b', role: 'owner', access: { ...prepaidExpired, billing_mode: 'weekly', wallet_state: 'not_applicable', reason_code: 'TRIAL_EXPIRED' } },
      { id: 'c', role: 'owner' },
    ]);

    setWorkspace({ id: 'a' });
    expect(selectCurrentAccess(useWorkspaceStore.getState())?.billing_mode).toBe('prepaid');
    setWorkspace({ id: 'b' });
    expect(selectCurrentAccess(useWorkspaceStore.getState())?.billing_mode).toBe('weekly');
    setWorkspace({ id: 'c' });
    expect(selectCurrentAccess(useWorkspaceStore.getState())).toBeNull();
    setWorkspace({ id: 'unknown' });
    expect(selectCurrentAccess(useWorkspaceStore.getState())).toBeNull();
  });

  it('is cleared with the session', () => {
    const { setBusinesses, setWorkspace, clearAuth } = useWorkspaceStore.getState();
    setBusinesses([{ id: 'a', role: 'owner', access: prepaidExpired }]);
    setWorkspace({ id: 'a' });
    clearAuth();
    expect(selectCurrentAccess(useWorkspaceStore.getState())).toBeNull();
  });

  it('/auth/me passes the per-business access object through unchanged', async () => {
    localStorage.setItem('orderpilot_session_active', 'true');
    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: { user: { id: 'u', name: 'n', email: 'e', is_superadmin: false }, businesses: [{ id: 'a', name: 'A', type: 'restaurant', role: 'owner', currency: 'PKR', access: prepaidExpired }] } }),
    } as any);
    const result = await authApi.me();
    expect(result.businesses[0].access).toEqual(prepaidExpired);
  });
});
