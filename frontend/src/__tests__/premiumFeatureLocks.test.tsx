// @vitest-environment jsdom
import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { ApiError, apiClient } from '../api/http';
import { useWorkspaceStore } from '../store/workspace.store';
import { premiumLockFor } from '../lib/premiumAccess';
import { PremiumFeatureGuard } from '../components/shared/PremiumFeatureGuard';
import { Sidebar } from '../components/layout/Sidebar';
import type { AccessStatus } from '../types';

vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});

const mounted = vi.fn();

function Probe() {
  mounted(); // stands in for a page whose queries would fetch restricted data
  return <div>premium content</div>;
}

const access = (over: Partial<AccessStatus> = {}): AccessStatus => ({
  billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient',
  new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED', ...over,
});
const funded = access({ wallet_state: 'sufficient', paid_features_restricted: false, reason_code: 'PREPAID_FUNDED' });
const activeTrial = access({ trial_state: 'active', wallet_state: 'insufficient', paid_features_restricted: false, reason_code: 'TRIAL_ACTIVE' });
const weekly = access({ billing_mode: 'weekly', wallet_state: 'not_applicable', trial_state: 'active', paid_features_restricted: false, reason_code: 'TRIAL_ACTIVE' });
const ALL = { analytics: true, knowledge_faqs: true, broadcast: false };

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

beforeEach(() => { localStorage.clear(); mounted.mockClear(); });
afterEach(cleanup);

describe('the lock decision', () => {
  it('follows plan first, then wallet, and never grants on unknown state', () => {
    expect(premiumLockFor('analytics', { analytics: false }, funded)).toBe('not_entitled');
    expect(premiumLockFor('analytics', { analytics: false }, access())).toBe('not_entitled'); // no wallet promise
    expect(premiumLockFor('analytics', ALL, access())).toBe('wallet_paused');
    expect(premiumLockFor('analytics', ALL, funded)).toBeNull();
    expect(premiumLockFor('analytics', ALL, activeTrial)).toBeNull(); // active trial needs no funds
    expect(premiumLockFor('analytics', ALL, weekly)).toBeNull();
    expect(premiumLockFor('analytics', ALL, null)).toBe('unknown');
    expect(premiumLockFor('knowledge_faqs', {}, funded)).toBe('unknown'); // flag not reported
    expect(premiumLockFor('analytics', { analytics: false }, null, true)).toBeNull(); // SuperAdmin follows the backend
    expect(premiumLockFor('broadcast', { broadcast: true }, funded)).toBe('unavailable');
  });
});

describe('direct navigation to a locked page', () => {
  it('shows the locked screen and never mounts the page, so nothing restricted is fetched', () => {
    open('a', 'owner', access(), ALL);
    guard('analytics');
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('wallet_paused');
    expect(mounted).not.toHaveBeenCalled();
    expect(screen.queryByText('premium content')).toBeNull();
  });

  it('wallet restriction: correct message and an Add Wallet Funds link to the billing tab for the owner', () => {
    open('a', 'owner', access(), ALL);
    guard('knowledge_faqs');
    expect(screen.getByText('Premium access is paused. Add verified wallet funds to restore eligible features.')).toBeTruthy();
    expect(screen.getByText('Add Wallet Funds').getAttribute('href')).toBe('/settings?tab=billing_usage');
  });

  it('the top-up link is only for roles that can open billing', () => {
    open('a', 'operator', access(), ALL);
    guard('analytics');
    expect(screen.getByText(/Premium access is paused/)).toBeTruthy();
    expect(screen.queryByText('Add Wallet Funds')).toBeNull();
  });

  it('a missing plan entitlement is neutral: no wallet promise, no top-up link, no invented upgrade flow', () => {
    open('a', 'owner', access(), { analytics: false, knowledge_faqs: false, broadcast: false });
    guard('analytics');
    expect(screen.getByText('This feature is not included in your current plan.')).toBeTruthy();
    expect(screen.queryByText(/wallet/i)).toBeNull();
    expect(screen.queryByText('Add Wallet Funds')).toBeNull();
    expect(screen.queryByText(/upgrade now|pay now|checkout/i)).toBeNull();
  });

  it('unknown access status locks with a retry instead of granting access', () => {
    open('a', 'owner', undefined, ALL);
    guard('analytics');
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('unknown');
    expect(screen.getByText('Try again')).toBeTruthy();
    expect(mounted).not.toHaveBeenCalled();
  });

  it('an entitled active trial, a funded prepaid and a weekly restaurant open the page', () => {
    for (const status of [activeTrial, funded, weekly]) {
      open('a', 'owner', status, ALL);
      const view = guard('analytics');
      expect(screen.getByText('premium content')).toBeTruthy();
      view.unmount();
    }
  });

  it('Broadcast shows an unavailable state, mounts nothing and offers no sending, even on an entitled funded plan', () => {
    open('a', 'owner', funded, { ...ALL, broadcast: true });
    guard('broadcast');
    expect(screen.getByText(/Broadcast campaigns are not available yet. Nothing is sent from this screen./)).toBeTruthy();
    expect(screen.queryByText(/send campaign|launch|schedule/i)).toBeNull();
    expect(mounted).not.toHaveBeenCalled();
  });
});

describe('state changes', () => {
  it('a verified top-up followed by a refresh unlocks the page in place', () => {
    open('a', 'owner', access(), ALL);
    guard('analytics');
    expect(screen.queryByText('premium content')).toBeNull();

    act(() => useWorkspaceStore.getState().setBusinesses([{ id: 'a', role: 'owner', access: funded }]));
    expect(screen.getByText('premium content')).toBeTruthy();
  });

  it('switching restaurants swaps the locks immediately and never carries one restaurant\'s entitlement to another', () => {
    open('a', 'owner', funded, ALL);
    guard('analytics');
    expect(screen.getByText('premium content')).toBeTruthy();

    act(() => {
      const s = useWorkspaceStore.getState();
      s.setBusinesses([{ id: 'a', role: 'owner', access: funded }, { id: 'b', role: 'owner', access: access() }]);
      s.setWorkspace({ id: 'b', features: { analytics: false, knowledge_faqs: false, broadcast: false } } as any);
    });
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('not_entitled');

    act(() => {
      const s = useWorkspaceStore.getState();
      s.setWorkspace({ id: 'c', features: ALL } as any); // a restaurant the list does not know: no status, nothing granted
    });
    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('unknown');
  });
});

describe('navigation and sessions', () => {
  it('premium entries stay visible in the sidebar with lock markers when unavailable, and without them when available', () => {
    open('a', 'owner', access(), { analytics: false, knowledge_faqs: true, broadcast: false });
    const view = render(<MemoryRouter><Sidebar /></MemoryRouter>);
    expect(screen.getAllByText('Analytics').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Knowledge').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Broadcast').length).toBeGreaterThan(0); // no longer hidden
    expect(screen.getAllByTestId('lock-analytics').length).toBeGreaterThan(0);
    expect(screen.getAllByTestId('lock-knowledge').length).toBeGreaterThan(0); // entitled but wallet-paused
    expect(screen.getAllByTestId('lock-broadcast').length).toBeGreaterThan(0);
    view.unmount();

    open('a', 'owner', funded, ALL);
    render(<MemoryRouter><Sidebar /></MemoryRouter>);
    expect(screen.queryAllByTestId('lock-analytics')).toHaveLength(0);
    expect(screen.queryAllByTestId('lock-knowledge')).toHaveLength(0);
    expect(screen.getAllByTestId('lock-broadcast').length).toBeGreaterThan(0);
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
    expect(ApiError).toBeDefined();
  });
});
