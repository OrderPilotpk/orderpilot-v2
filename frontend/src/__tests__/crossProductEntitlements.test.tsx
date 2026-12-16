// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { StoreLinkCard } from '../features/dashboard/StoreLinkCard';
import { buildGoLive } from '../features/dashboard/goLive';
import { WhatsAppReconnectBanner } from '../components/layout/WhatsAppReconnectBanner';
import type { EntitlementState, FeatureEntitlement } from '../types';

const getStorefrontDomain = vi.fn();
vi.mock('../api/workspace.api', () => ({ workspaceApi: { getStorefrontDomain: (...a: unknown[]) => getStorefrontDomain(...a), getWorkspace: vi.fn() } }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});
vi.mock('../features/billing/subscription/subscriptionBillingApi', () => ({
  subscriptionBillingApi: { getRecommendations: vi.fn().mockResolvedValue({ feature: 'x', label: null, description: null, plans: [], pending_request: null }), requestUpgrade: vi.fn(), withdrawUpgrade: vi.fn() },
}));
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({ connection: { transport: 'meta_cloud', lastError: 'META_TOKEN_INVALID: expired' } }),
}));

const ent = (feature: string, allowed: boolean, state: EntitlementState = allowed ? 'core' : 'not_purchased'): FeatureEntitlement => ({
  feature, state, allowed, source: 'monthly_plan', reason_code: allowed ? null : 'FEATURE_NOT_IN_PLAN', addon_sku: null, ends_at: null,
});

/** A monthly restaurant whose plan has exactly these modules. */
function plan(included: string[]) {
  const all = ['public_storefront', 'web_ordering', 'website_customization', 'table_ordering', 'meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'analytics'];
  const entitlements: Record<string, FeatureEntitlement> = {};
  for (const f of all) entitlements[f] = ent(f, included.includes(f));
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id: 'b1', role: 'owner', access: { billing_mode: 'monthly', trial_state: 'none', wallet_state: 'none', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'MONTHLY' } }] as any);
  s.setWorkspace({ id: 'b1', name: 'Hub', vertical: 'restaurant', billingModel: 'monthly_subscription', features: Object.fromEntries(all.map((f) => [f, included.includes(f)])), entitlements } as any);
  s.setUser({ role: 'owner' as any });
}

const wrap = (ui: React.ReactElement) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);

beforeEach(() => { localStorage.clear(); getStorefrontDomain.mockReset().mockResolvedValue({ domain: 'hub.example.test', status: 'active', default_url: 'https://hub.example.test' }); });
afterEach(cleanup);

describe('Overview store link follows the public page, not the website customization', () => {
  it('no public page in the plan: no address, no copy, no share, no open; a lock notice instead', async () => {
    plan(['meta_cloud_api', 'whatsapp_gateway', 'ai_bot']);
    wrap(<StoreLinkCard businessId="b1" storeName="Hub" />);
    expect(await screen.findByTestId('module-lock-public_storefront')).toBeTruthy();
    expect(screen.queryByTestId('store-link-url')).toBeNull();
    expect(screen.queryByText('Copy link')).toBeNull();
    expect(screen.queryByText('Open store')).toBeNull();
    expect(getStorefrontDomain).not.toHaveBeenCalled();   // the address is not even requested
  });

  it('public page included, website customization excluded: the link stays usable (only customization is locked)', async () => {
    plan(['public_storefront', 'web_ordering']);
    wrap(<StoreLinkCard businessId="b1" storeName="Hub" />);
    await waitFor(() => expect(screen.getByTestId('store-link-url')).toBeTruthy());
    expect(screen.getByText('Copy link')).toBeTruthy();
    expect(screen.queryByTestId('module-lock-public_storefront')).toBeNull();
  });
});

describe('the go-live checklist only asks for what the plan has', () => {
  const base = { menuItemCount: 3, whatsappConnected: false, orderCount: 0, tableCount: null, dineInEnabled: false };
  it('no WhatsApp in the plan: no Connect WhatsApp step', () => {
    expect(buildGoLive({ ...base, whatsappInPlan: false }).steps.map((s) => s.id)).toEqual(['menu', 'order']);
    expect(buildGoLive({ ...base }).steps.map((s) => s.id)).toEqual(['menu', 'whatsapp', 'order']);
  });
  it('no public page in the plan: the first-order step no longer points at a store link', () => {
    expect(buildGoLive({ ...base, storefrontInPlan: false }).steps.find((s) => s.id === 'order')!.detail).not.toMatch(/store link/);
    expect(buildGoLive({ ...base }).steps.find((s) => s.id === 'order')!.detail).toMatch(/store link/);
  });
});

describe('WhatsApp warnings exist only when WhatsApp is part of the plan', () => {
  it('the reconnect banner is hidden without WhatsApp and shown with it', () => {
    plan(['public_storefront']);
    const { unmount } = wrap(<WhatsAppReconnectBanner />);
    expect(screen.queryByTestId('whatsapp-reconnect-banner')).toBeNull();
    unmount();
    plan(['meta_cloud_api', 'whatsapp_gateway']);
    wrap(<WhatsAppReconnectBanner />);
    expect(screen.getByTestId('whatsapp-reconnect-banner')).toBeTruthy();
  });
});
