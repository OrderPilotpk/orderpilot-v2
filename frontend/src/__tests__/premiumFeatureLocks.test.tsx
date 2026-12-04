// @vitest-environment jsdom
import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { ApiError, apiClient } from '../api/http';
import { workspaceApi } from '../api/workspace.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { premiumLockFor } from '../lib/premiumAccess';
import { PremiumFeatureGuard } from '../components/shared/PremiumFeatureGuard';
import { Sidebar } from '../components/layout/Sidebar';
import type { AccessStatus } from '../types';

// The sidebar counts customers who replied in a chat the team took over; these tests are not about the inbox.
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('../api/workspace.api', () => ({ workspaceApi: { getWorkspace: vi.fn() } }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});

const mounted = vi.fn();

function Probe() {
  mounted(); // stands in for a page whose queries fetch its data
  return <div>premium content</div>;
}

const access = (over: Partial<AccessStatus> = {}): AccessStatus => ({
  billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient',
  new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED', ...over,
});
const funded = access({ wallet_state: 'sufficient', paid_features_restricted: false, reason_code: 'PREPAID_FUNDED' });
const ALL = { analytics: true, knowledge_faqs: true, broadcast: false };
const NONE = { analytics: false, knowledge_faqs: false, broadcast: false };

function open(id: string, role: string, status: AccessStatus | undefined, features: Record<string, boolean>, extra: Record<string, unknown> = {}) {
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id, role, access: status }]);
  s.setWorkspace({ id, name: 'Hub', vertical: 'restaurant', features, ...extra } as any);
  s.setUser({ role: role as any });
}

const guard = (feature: 'analytics' | 'knowledge_faqs' | 'broadcast') => render(
  <MemoryRouter><PremiumFeatureGuard feature={feature}><Probe /></PremiumFeatureGuard></MemoryRouter>,
);

beforeEach(() => { localStorage.clear(); mounted.mockClear(); vi.mocked(workspaceApi.getWorkspace).mockReset(); });
afterEach(cleanup);

describe('the lock decision follows only the feature flags Laravel reported', () => {
  it('opens on a true flag, locks on a false one, and grants nothing when the flag is missing', () => {
    expect(premiumLockFor('analytics', ALL)).toBeNull();
    expect(premiumLockFor('knowledge_faqs', ALL)).toBeNull();
    expect(premiumLockFor('analytics', NONE)).toBe('not_entitled');
    expect(premiumLockFor('knowledge_faqs', {})).toBe('unknown');
    expect(premiumLockFor('analytics', undefined)).toBe('unknown');
    expect(premiumLockFor('analytics', NONE, true)).toBeNull(); // SuperAdmin follows the backend
    expect(premiumLockFor('broadcast', { broadcast: true })).toBe('unavailable');
  });
});

describe('Knowledge and Analytics for a prepaid restaurant', () => {
  it('open with an empty wallet, an expired trial and no wallet warning on the page', () => {
    for (const feature of ['analytics', 'knowledge_faqs'] as const) {
      open('a', 'owner', access(), ALL);
      const view = guard(feature);
      expect(screen.getByText('premium content')).toBeTruthy();
      expect(screen.queryByTestId('premium-locked')).toBeNull();
      expect(screen.queryByText(/Premium access is paused/)).toBeNull();
      expect(screen.queryByText('Add Wallet Funds')).toBeNull();
      view.unmount();
    }
  });

  it('stay open when the wallet becomes funded or empty again (the wallet is not an input)', () => {
    open('a', 'owner', access(), ALL);
    guard('analytics');
    expect(screen.getByText('premium content')).toBeTruthy();
    act(() => useWorkspaceStore.getState().setBusinesses([{ id: 'a', role: 'owner', access: funded }]));
    expect(screen.getByText('premium content')).toBeTruthy();
    act(() => useWorkspaceStore.getState().setBusinesses([{ id: 'a', role: 'owner', access: access() }]));
    expect(screen.getByText('premium content')).toBeTruthy();
  });

  it('lock only when Laravel reports the feature off (a deliberate SuperAdmin switch-off or a legacy weekly plan)', () => {
    open('a', 'owner', access({ billing_mode: 'weekly', wallet_state: 'not_applicable', trial_state: 'active' }), NONE);
    guard('analytics');
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('not_entitled');
    expect(screen.getByText('This feature is not included in your current plan.')).toBeTruthy();
    expect(mounted).not.toHaveBeenCalled(); // nothing fetched while locked
    expect(screen.queryByText(/wallet/i)).toBeNull();
    expect(screen.queryByText('Add Wallet Funds')).toBeNull();
    expect(screen.queryByText(/upgrade now|pay now|checkout/i)).toBeNull();
  });

  it('a switch-off applied later takes effect immediately when the workspace is re-read', () => {
    open('a', 'owner', access(), ALL);
    guard('knowledge_faqs');
    expect(screen.getByText('premium content')).toBeTruthy();
    act(() => useWorkspaceStore.getState().setWorkspace({ features: { ...ALL, knowledge_faqs: false } } as any));
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('not_entitled');
  });

  it('a missing flag locks with a retry that re-reads the workspace and then opens', async () => {
    open('a', 'owner', undefined, {});
    guard('analytics');
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('unknown');
    expect(mounted).not.toHaveBeenCalled();

    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue({ id: 'a', name: 'Hub', vertical: 'restaurant', features: ALL } as any);
    fireEvent.click(screen.getByText('Try again'));
    await waitFor(() => expect(screen.getByText('premium content')).toBeTruthy());
  });

  it('a failed retry stays locked and keeps the session', async () => {
    open('a', 'owner', undefined, {});
    localStorage.setItem('orderpilot_session_active', 'true');
    guard('analytics');
    vi.mocked(workspaceApi.getWorkspace).mockRejectedValue(new ApiError('Server error', 500));
    fireEvent.click(screen.getByText('Try again'));
    await waitFor(() => expect(workspaceApi.getWorkspace).toHaveBeenCalled());
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('unknown');
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
  });

  it('switching restaurants swaps the result immediately and never carries one restaurant\'s flags to another', () => {
    open('a', 'owner', funded, ALL);
    guard('analytics');
    expect(screen.getByText('premium content')).toBeTruthy();

    act(() => {
      const s = useWorkspaceStore.getState();
      s.setBusinesses([{ id: 'a', role: 'owner', access: funded }, { id: 'b', role: 'owner', access: access() }]);
      s.setWorkspace({ id: 'b', features: NONE } as any);
    });
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('not_entitled');

    act(() => {
      useWorkspaceStore.getState().setWorkspace({ id: 'c', features: {} } as any); // a restaurant that reported nothing
    });
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('unknown');
  });
});

describe('Broadcast', () => {
  it('shows a coming-soon state, mounts nothing and offers no sending, even on an entitled funded plan', () => {
    open('a', 'owner', funded, { ...ALL, broadcast: true });
    guard('broadcast');
    expect(screen.getByText('Broadcast is coming soon')).toBeTruthy();
    expect(screen.getByText(/Broadcast campaigns are coming soon and are not available yet. Nothing is sent from this screen./)).toBeTruthy();
    expect(screen.queryByText(/send campaign|launch|schedule/i)).toBeNull();
    expect(mounted).not.toHaveBeenCalled();
  });
});

describe('navigation and sessions', () => {
  it('Knowledge and Analytics carry no lock marker when on; Broadcast keeps its marker; entries stay visible', () => {
    open('a', 'owner', access(), ALL);
    const view = render(<MemoryRouter><Sidebar /></MemoryRouter>);
    expect(screen.getAllByText('Analytics').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Knowledge').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Broadcast').length).toBeGreaterThan(0);
    expect(screen.queryAllByTestId('lock-analytics')).toHaveLength(0);
    expect(screen.queryAllByTestId('lock-knowledge')).toHaveLength(0);
    expect(screen.getAllByTestId('lock-broadcast').length).toBeGreaterThan(0);
    view.unmount();

    // A feature Laravel reports as off stays visible with a lock.
    open('a', 'owner', access(), { analytics: false, knowledge_faqs: true, broadcast: false });
    render(<MemoryRouter><Sidebar /></MemoryRouter>);
    expect(screen.getAllByTestId('lock-analytics').length).toBeGreaterThan(0);
    expect(screen.queryAllByTestId('lock-knowledge')).toHaveLength(0);
  });

  it('a premium 403 never ends the session or clears the workspace', async () => {
    open('a', 'owner', access(), ALL);
    localStorage.setItem('orderpilot_session_active', 'true');
    localStorage.setItem('orderpilot_business_id', 'a');
    for (const code of ['FEATURE_NOT_ENTITLED', 'PREMIUM_ACCESS_RESTRICTED']) {
      global.fetch = vi.fn().mockResolvedValue({ ok: false, status: 403, statusText: 'x', json: async () => ({ error: { code, message: 'Locked' } }) } as any);
      await expect(apiClient('/analytics/overview')).rejects.toMatchObject({ status: 403, code });
      expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
      expect(localStorage.getItem('orderpilot_business_id')).toBe('a');
      expect(useWorkspaceStore.getState().currentWorkspace.id).toBe('a');
    }
  });
});
