// @vitest-environment jsdom
if (typeof window !== 'undefined' && !window.ResizeObserver) {
  window.ResizeObserver = class ResizeObserver {
    observe() {}
    unobserve() {}
    disconnect() {}
  };
}
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { SignupPage } from '../features/auth/SignupPage';
import { authApi } from '../api/auth.api';
import { subscriptionBillingApi, type PublicSubscriptionPlanVersion } from '../api/subscription-billing.api';

const plan: PublicSubscriptionPlanVersion = {
  plan_id: 'starter', version_id: 'version-1', version: 1, name: 'Starter', description: null,
  price_minor: 99000, currency: 'PKR', staff_limit: 3, features: [],
};

let root: Root;
let host: HTMLDivElement;

const render = () => {
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  act(() => root.render(<MemoryRouter><SignupPage /></MemoryRouter>));
};

const setInput = (id: string, value: string) => {
  const input = host.querySelector(`#${id}`) as HTMLInputElement;
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(input, value);
  input.dispatchEvent(new Event('input', { bubbles: true }));
  input.dispatchEvent(new Event('change', { bubbles: true }));
};

const openOperationalSetup = async () => {
  await act(async () => {
    setInput('businessName', 'Urban Bites');
    setInput('phone', '3123456789');
    setInput('email', 'owner@urbanbites.pk');
    setInput('address', '123 Test Street, Hyderabad');
    setInput('name', 'Ali Raza');
    setInput('password', 'SecurePass1!');
    host.querySelector<HTMLInputElement>('#terms')?.click();
  });
  await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Next Step'))?.click(); });
  await vi.waitFor(() => expect(host.textContent).toContain('Billing Model'));
};

const monthlyCard = () => [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Monthly Subscription')) as HTMLButtonElement;
const submit = async () => act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit Registration Request'))?.click(); });

describe('SignupPage Monthly availability', () => {
  beforeEach(() => {
    (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
    vi.spyOn(authApi, 'signup').mockResolvedValue({ token: null, approval_pending: true, message: '', user: { id: 'owner-1', name: 'Ali Raza', email: 'owner@urbanbites.pk', phone: null, role: 'owner', avatarUrl: '' }, business: null });
  });

  afterEach(() => {
    act(() => root?.unmount());
    host?.remove();
    vi.restoreAllMocks();
  });

  it('disables Monthly while plans load and when the public catalog is empty or unavailable', async () => {
    let resolvePlans: (plans: PublicSubscriptionPlanVersion[]) => void = () => undefined;
    vi.spyOn(subscriptionBillingApi, 'publicPlans').mockReturnValue(new Promise((resolve) => { resolvePlans = resolve; }));
    render();
    await openOperationalSetup();
    expect(monthlyCard().disabled).toBe(true);
    expect(monthlyCard().getAttribute('aria-describedby')).toBe('monthly-plan-availability');
    expect(host.textContent).toContain('Monthly plans are loading');

    await act(async () => { resolvePlans([]); });
    await vi.waitFor(() => expect(host.textContent).toContain('Monthly plans currently unavailable'));
    expect(monthlyCard().disabled).toBe(true);

    act(() => root.unmount()); host.remove();
    vi.restoreAllMocks();
    vi.spyOn(subscriptionBillingApi, 'publicPlans').mockRejectedValue(new Error('catalog unavailable'));
    render();
    await openOperationalSetup();
    await vi.waitFor(() => expect(host.textContent).toContain('Monthly plans currently unavailable'));
    expect(monthlyCard().disabled).toBe(true);
  });

  it('enables Monthly only for a current plan and submits that exact plan version ID', async () => {
    vi.spyOn(subscriptionBillingApi, 'publicPlans').mockResolvedValue([plan]);
    render();
    await openOperationalSetup();
    await vi.waitFor(() => expect(monthlyCard().disabled).toBe(false));
    expect(host.textContent).toContain('14-day trial');
    await act(async () => { monthlyCard().click(); });
    await vi.waitFor(() => expect(host.textContent).toContain('Starter'));
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Starter'))?.click(); });
    await submit();
    await vi.waitFor(() => expect(authApi.signup).toHaveBeenCalled());
    expect(authApi.signup).toHaveBeenCalledWith(expect.objectContaining({
      requested_billing_model: 'monthly_subscription', requested_plan_version_id: 'version-1',
    }));
    await vi.waitFor(() => expect(host.textContent).toContain('14-Day Free Trial'));
    expect(host.textContent).not.toContain('3-Day Free Trial');
  });

  it('keeps Pay Per Order available and never submits a Monthly plan ID when Monthly is unavailable', async () => {
    vi.spyOn(subscriptionBillingApi, 'publicPlans').mockResolvedValue([]);
    render();
    await openOperationalSetup();
    await vi.waitFor(() => expect(monthlyCard().disabled).toBe(true));
    await submit();
    await vi.waitFor(() => expect(authApi.signup).toHaveBeenCalled());
    expect(authApi.signup).toHaveBeenCalledWith(expect.objectContaining({
      requested_billing_model: 'pay_per_order', requested_plan_version_id: undefined,
    }));
    await vi.waitFor(() => expect(host.textContent).toContain('Registration Received!'));
    expect(host.textContent).toContain('Pay Per Order billing model will be activated');
    expect(host.textContent).not.toContain('3-Day Free Trial');
  });
});
