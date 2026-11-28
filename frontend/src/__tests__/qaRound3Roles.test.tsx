// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, renderHook, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { Sidebar } from '../components/layout/Sidebar';
import { useWorkspaceStore } from '../store/workspace.store';
import { useSubscription } from '../hooks/useSubscription';
import { useAnalytics } from '../hooks/useAnalytics';
import { subscriptionApi } from '../api/subscription.api';
import { analyticsApi } from '../api/analytics.api';
import { canReadSubscriptionAndAnalytics, roleLabel } from '../lib/roleAccess';

function wrapper({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return <QueryClientProvider client={client}><MemoryRouter>{children}</MemoryRouter></QueryClientProvider>;
}

function signIn(role: string, extra: Record<string, unknown> = {}) {
  useWorkspaceStore.setState({
    currentWorkspace: { id: 'biz_1', name: 'Turkish Hub', slug: 'turkish-hub', vertical: 'restaurant' } as any,
    currentUser: { id: 'u1', name: 'Sam Operator', email: 's@example.com', role, is_superadmin: false, ...extra } as any,
    businesses: [{ id: 'biz_1', name: 'Turkish Hub', role }] as any,
  });
}

beforeEach(() => {
  vi.restoreAllMocks();
  vi.spyOn(subscriptionApi, 'getSubscription').mockResolvedValue({ subscription: undefined, usage: undefined } as any);
  vi.spyOn(subscriptionApi, 'getPlans').mockResolvedValue({ plans: [] } as any);
  vi.spyOn(analyticsApi, 'getOverview').mockResolvedValue({} as any);
});
afterEach(() => cleanup());

describe('role words under the signed-in name', () => {
  it('names each role from the open business instead of always saying Owner', () => {
    expect(roleLabel('owner')).toBe('Owner');
    expect(roleLabel('Manager')).toBe('Manager');
    expect(roleLabel('operator')).toBe('Operator');
    expect(roleLabel('owner', true)).toBe('Super admin');
  });

  it.each([
    ['owner', 'Owner • Online'],
    ['manager', 'Manager • Online'],
    ['operator', 'Operator • Online'],
  ])('shows "%s" as "%s" in the sidebar', (role, text) => {
    signIn(role);
    render(<Sidebar />, { wrapper });
    expect(screen.getByText(text)).toBeTruthy();
    if (role === 'operator') expect(screen.queryByText('Owner • Online')).toBeNull();
  });

  it('uses the role of the open business when it differs from the cached user role', () => {
    signIn('owner');
    useWorkspaceStore.setState({ businesses: [{ id: 'biz_1', name: 'Turkish Hub', role: 'operator' }] as any });
    render(<Sidebar />, { wrapper });
    expect(screen.getByText('Operator • Online')).toBeTruthy();
  });

  it('says Super admin for a platform administrator', () => {
    signIn('', { is_superadmin: true });
    useWorkspaceStore.setState({ businesses: [] });
    render(<Sidebar />, { wrapper });
    expect(screen.getByText('Super admin • Online')).toBeTruthy();
  });
});

describe('no calls the role may not make', () => {
  it('only owners and managers may read subscription, plans and analytics', () => {
    expect(canReadSubscriptionAndAnalytics('owner')).toBe(true);
    expect(canReadSubscriptionAndAnalytics('manager')).toBe(true);
    expect(canReadSubscriptionAndAnalytics('operator')).toBe(false);
    expect(canReadSubscriptionAndAnalytics('')).toBe(false);
  });

  it('an operator never asks for the subscription, the plans or the analytics', async () => {
    signIn('operator');
    renderHook(() => useSubscription(), { wrapper });
    const analytics = renderHook(() => useAnalytics({ preset: 'today' }), { wrapper });

    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(subscriptionApi.getSubscription).not.toHaveBeenCalled();
    expect(subscriptionApi.getPlans).not.toHaveBeenCalled();
    expect(analyticsApi.getOverview).not.toHaveBeenCalled();
    expect(analytics.result.current.roleForbidden).toBe(true);
  });

  it.each(['owner', 'manager'])('a %s still gets the data', async (role) => {
    signIn(role);
    renderHook(() => useSubscription(), { wrapper });
    const analytics = renderHook(() => useAnalytics({ preset: 'today' }), { wrapper });

    await waitFor(() => {
      expect(subscriptionApi.getSubscription).toHaveBeenCalledTimes(1);
      expect(subscriptionApi.getPlans).toHaveBeenCalledTimes(1);
      expect(analyticsApi.getOverview).toHaveBeenCalledTimes(1);
    });
    expect(analytics.result.current.roleForbidden).toBe(false);
  });
});
