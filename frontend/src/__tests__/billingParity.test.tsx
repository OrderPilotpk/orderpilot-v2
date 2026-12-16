// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { ChangePlanDialog } from '../components/shared/ChangePlanDialog';
import { ManageSubscriptionCard } from '../features/billing/subscription/ManageSubscriptionCard';
import { subscriptionBillingApi, type OwnerSubscription } from '../features/billing/subscription/subscriptionBillingApi';

vi.mock('../features/billing/subscription/subscriptionBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/billing/subscription/subscriptionBillingApi')>();
  return { subscriptionBillingApi: { ...actual.subscriptionBillingApi, getRecommendations: vi.fn(), requestUpgrade: vi.fn(), withdrawUpgrade: vi.fn(), cancelSubscription: vi.fn(), resumeSubscription: vi.fn(), getOverview: vi.fn() } };
});

const plan = (slug: string, name: string, price: number, keys: string[], current = false) => ({
  slug, name, description: null, plan_id: `p-${slug}`, plan_version_id: `v-${slug}`, is_current: current,
  price: { amount_minor: price, currency: 'PKR', interval: 'month' }, features: keys.map((k) => ({ key: k, label: `Label ${k}` })),
});

function wrap(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return { client, ...render(<QueryClientProvider client={client}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>) };
}

beforeEach(() => {
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setWorkspace({ id: 'b1', name: 'Hub', vertical: 'restaurant', timezone: 'UTC' } as any);
  s.setUser({ role: 'owner' as any });
  vi.mocked(subscriptionBillingApi.getRecommendations).mockResolvedValue({
    feature: 'plan_change', label: null, description: null, pending_request: null,
    plans: [plan('wa', 'WhatsApp', 300000, ['ai_bot', 'analytics'], true), plan('web', 'Web', 400000, ['public_storefront', 'web_ordering', 'analytics']), plan('free', 'Lite', 300000, ['public_storefront'])],
  });
});
afterEach(() => { cleanup(); vi.clearAllMocks(); });

describe('Change plan compares every published plan with the current one', () => {
  it('shows the price difference, what is gained and lost, when it starts, and that nothing is charged now', async () => {
    wrap(<ChangePlanDialog open onOpenChange={() => {}} />);
    expect(await screen.findByTestId('plan-card-web')).toBeTruthy();
    expect(screen.getByTestId('price-diff-web').textContent).toMatch(/\+.*1,000.*a month/);
    expect(screen.getByTestId('price-diff-free').textContent).toMatch(/Same price/);
    expect(screen.getByTestId('gain-web-public_storefront')).toBeTruthy();     // new in Web
    expect(screen.queryByTestId('gain-web-analytics')).toBeNull();             // already in the current plan
    expect(screen.getByTestId('lose-web-ai_bot')).toBeTruthy();                // would be lost
    expect(screen.getByTestId('effective-web').textContent).toMatch(/next renewal.*No immediate charge/);
  });

  it('recommends the cheapest plan that includes the feature the owner came from', async () => {
    wrap(<ChangePlanDialog open onOpenChange={() => {}} feature="web_ordering" />);
    await screen.findByTestId('plan-card-web');
    expect(screen.getByTestId('plan-card-web').textContent).toMatch(/Recommended/);
    expect(screen.getByTestId('plan-card-free').textContent).not.toMatch(/Recommended/);
  });
});

describe('the owner can cancel at the end of the paid period and take it back', () => {
  const sub = (over: Partial<OwnerSubscription> = {}) => ({ state: 'active', cancel_at_period_end: false, covered_until: '2026-12-31T10:00:00Z', ...over }) as OwnerSubscription;

  it('asks for confirmation, says nothing ends sooner and nothing is refunded, then cancels', async () => {
    vi.mocked(subscriptionBillingApi.cancelSubscription).mockResolvedValue({ subscription: sub({ cancel_at_period_end: true }) } as any);
    wrap(<ManageSubscriptionCard sub={sub()} workspaceId="b1" timezone="UTC" servicingOff={false} />);
    fireEvent.click(screen.getByTestId('cancel-subscription'));
    const dialog = await screen.findByTestId('cancel-subscription-dialog');
    expect(dialog.textContent).toMatch(/not refunded/);
    expect(dialog.textContent).toMatch(/keeps working/);
    expect(subscriptionBillingApi.cancelSubscription).not.toHaveBeenCalled();
    fireEvent.click(screen.getByTestId('confirm-cancel-subscription'));
    await waitFor(() => expect(subscriptionBillingApi.cancelSubscription).toHaveBeenCalledTimes(1));
  });

  it('a cancelling subscription offers to keep it, and an ended one offers neither', async () => {
    vi.mocked(subscriptionBillingApi.resumeSubscription).mockResolvedValue({ subscription: sub() } as any);
    const { unmount } = wrap(<ManageSubscriptionCard sub={sub({ cancel_at_period_end: true })} workspaceId="b1" timezone="UTC" servicingOff={false} />);
    fireEvent.click(screen.getByTestId('resume-subscription'));
    await waitFor(() => expect(subscriptionBillingApi.resumeSubscription).toHaveBeenCalledTimes(1));
    unmount();
    wrap(<ManageSubscriptionCard sub={sub({ state: 'expired' })} workspaceId="b1" timezone="UTC" servicingOff={false} />);
    expect(screen.queryByTestId('manage-subscription-card')).toBeNull();
    cleanup();
    wrap(<ManageSubscriptionCard sub={sub({ state: 'grace' })} workspaceId="b1" timezone="UTC" servicingOff={false} />);
    expect(screen.queryByTestId('manage-subscription-card'), 'in grace the paid period is over, so no "keeps working until <past date>" card').toBeNull();
  });

  it('is disabled while servicing is off', () => {
    wrap(<ManageSubscriptionCard sub={sub()} workspaceId="b1" timezone="UTC" servicingOff />);
    expect((screen.getByTestId('cancel-subscription') as HTMLButtonElement).disabled).toBe(true);
  });
});
