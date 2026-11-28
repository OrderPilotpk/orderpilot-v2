// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { workspaceApi } from '../api/workspace.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { premiumLockFor } from '../lib/premiumAccess';
import { PremiumFeatureGuard } from '../components/shared/PremiumFeatureGuard';
import { aiStatusLabel } from '../features/settings/SettingsPage';
import type { FeatureEntitlement, EntitlementState } from '../types';

/**
 * Phase 6: the dashboard displays the canonical entitlement Laravel reports (backend-enforced); it never grants anything itself.
 */
const ent = (feature: string, state: EntitlementState, extra: Partial<FeatureEntitlement> = {}): FeatureEntitlement => ({
  feature, state, allowed: ['core', 'trial', 'paid_addon'].includes(state), source: 'catalog', reason_code: null, addon_sku: null, ends_at: null, ...extra,
});

function open(features: Record<string, boolean>, entitlements?: Record<string, FeatureEntitlement>) {
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id: 'b1', role: 'owner' }]);
  s.setWorkspace({ id: 'b1', name: 'Hub', vertical: 'restaurant', features, entitlements } as any);
  s.setUser({ role: 'owner' as any });
}

const mounted = vi.fn();
function Probe() {
  mounted();
  return <div>feature content</div>;
}

beforeEach(() => { localStorage.clear(); mounted.mockClear(); });
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('the lock follows the reported entitlement state', () => {
  it('maps every state, and the entitlement wins over a stale boolean flag', () => {
    const flags = { analytics: true, knowledge_faqs: true };
    expect(premiumLockFor('analytics', flags, false, { analytics: ent('analytics', 'core') })).toBeNull();
    expect(premiumLockFor('analytics', flags, false, { analytics: ent('analytics', 'trial') })).toBeNull();
    expect(premiumLockFor('analytics', flags, false, { analytics: ent('analytics', 'paid_addon') })).toBeNull();
    expect(premiumLockFor('analytics', flags, false, { analytics: ent('analytics', 'not_purchased') })).toBe('not_purchased');
    expect(premiumLockFor('analytics', flags, false, { analytics: ent('analytics', 'administratively_denied') })).toBe('administratively_denied');
    expect(premiumLockFor('analytics', flags, false, { analytics: ent('analytics', 'unavailable') })).toBe('unavailable');
    // Without an entitlement the boolean flag still decides (backward compatible).
    expect(premiumLockFor('knowledge_faqs', { knowledge_faqs: false }, false, {})).toBe('not_entitled');
    // Broadcast is never usable, whatever is reported.
    expect(premiumLockFor('broadcast', { broadcast: true }, false, { broadcast: ent('broadcast', 'core') })).toBe('unavailable');
  });

  it('never mounts a feature the backend denied, and says why', () => {
    open({ analytics: true }, { analytics: ent('analytics', 'administratively_denied', { reason_code: 'ADMIN_OVERRIDE_DISABLED' }) });
    render(<MemoryRouter><PremiumFeatureGuard feature="analytics"><Probe /></PremiumFeatureGuard></MemoryRouter>);

    expect(screen.getByTestId('premium-locked').getAttribute('data-lock')).toBe('administratively_denied');
    expect(screen.getByText('OrderPilot has turned this feature off for your restaurant.')).toBeTruthy();
    expect(mounted).not.toHaveBeenCalled();
  });

  it('opens a core feature of a PAYG restaurant', () => {
    open({ knowledge_faqs: true }, { knowledge_faqs: ent('knowledge_faqs', 'core') });
    render(<MemoryRouter><PremiumFeatureGuard feature="knowledge_faqs"><Probe /></PremiumFeatureGuard></MemoryRouter>);

    expect(screen.getByText('feature content')).toBeTruthy();
    expect(mounted).toHaveBeenCalled();
  });

  it('a not-purchased add-on says nothing is charged and offers no purchase', () => {
    open({ analytics: false }, { analytics: ent('analytics', 'not_purchased', { addon_sku: 'x' }) });
    render(<MemoryRouter><PremiumFeatureGuard feature="analytics"><Probe /></PremiumFeatureGuard></MemoryRouter>);

    expect(screen.getByText(/Nothing is charged to your wallet/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: /buy|purchase|upgrade/i })).toBeNull();
  });
});

describe('the workspace carries the entitlements and billing model from Laravel', () => {
  it('maps entitlements and billing_model, and keeps the boolean flags', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: {
        id: 'b1', name: 'Hub', vertical: 'restaurant', plan: 'payg', billing_model: 'payg', ai_entitled: true, ai_effective_enabled: false,
        ai_disabled_reason: 'PREPAID_TOP_UP_REQUIRED', features: { ai_bot: true, analytics: true },
        entitlements: { ai_bot: ent('ai_bot', 'core'), broadcast: ent('broadcast', 'unavailable', { reason_code: 'FEATURE_NOT_AVAILABLE' }) },
      } }),
    } as any));

    const ws = await workspaceApi.getWorkspace();

    expect(ws.billingModel).toBe('payg');
    expect(ws.plan).toBe('payg');
    expect(ws.features).toEqual({ ai_bot: true, analytics: true });
    expect(ws.entitlements?.ai_bot.state).toBe('core');
    expect(ws.entitlements?.broadcast.allowed).toBe(false);
  });

  it('a workspace without entitlements (older backend) still works from the flags', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { id: 'b1', name: 'Hub', vertical: 'restaurant', features: { analytics: true } } }) } as any));
    const ws = await workspaceApi.getWorkspace();

    expect(ws.entitlements).toBeUndefined();
    expect(premiumLockFor('analytics', ws.features, false, ws.entitlements)).toBeNull();
  });
});

describe('the AI badge states the real reason', () => {
  it('a PAYG restaurant paused after the trial is told to top up, never that its plan is missing', () => {
    expect(aiStatusLabel('PREPAID_TOP_UP_REQUIRED', true, true, true)).toBe('Paused — Top up your wallet to resume new AI orders');
    expect(aiStatusLabel('ADMIN_OVERRIDE_DISABLED', true, false, true)).toBe('Disabled by Admin Override');
    expect(aiStatusLabel('ACCOUNT_NOT_OPERATIONAL', true, false, true)).toBe('Unavailable — Account not active');
    expect(aiStatusLabel('AI_REQUESTED_DISABLED', true, true, false)).toBe('Turned Off');
  });

  it('legacy reasons keep their wording', () => {
    expect(aiStatusLabel('PLAN_NOT_CONFIGURED', false, false, true)).toBe('Unavailable — Plan not configured');
    expect(aiStatusLabel('FEATURE_NOT_ENTITLED', true, false, true)).toBe('Unavailable — Feature not entitled');
  });
});
