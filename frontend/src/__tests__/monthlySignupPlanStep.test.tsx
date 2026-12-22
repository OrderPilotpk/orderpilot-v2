// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const signup = vi.fn();
vi.mock('../api/auth.api', () => ({
  authApi: { signup: (...args: unknown[]) => signup(...args), resendVerification: vi.fn() },
}));

const getConfig = vi.fn();
const getPublicPlans = vi.fn();
vi.mock('../api/onboarding.api', () => ({
  onboardingApi: { getConfig: (...a: unknown[]) => getConfig(...a), getPublicPlans: (...a: unknown[]) => getPublicPlans(...a) },
}));

import { SignupPage } from '../features/auth/SignupPage';
import { continueToStep, clearSignupDraft } from './signupTestSteps';
import { useWorkspaceStore } from '../store/workspace.store';

const PLAN = {
  slug: 'starter', version: 3, name: 'Starter', description: 'WhatsApp ordering', price: { amount_minor: 500000, currency: 'PKR', interval: 'month' },
  features: [{ key: 'ai_bot', label: 'WhatsApp AI assistant' }], limits: [], is_recommended: true, display_order: 1,
};
const OTHER = { ...PLAN, slug: 'growth', name: 'Growth', version: 1, price: { amount_minor: 900000, currency: 'PKR', interval: 'month' }, is_recommended: false, features: [] };

function fillValidForm(container: HTMLElement) {
  fireEvent.change(container.querySelector('#businessName')!, { target: { value: 'Burger House Latifabad' } });
  fireEvent.change(container.querySelector('#phone')!, { target: { value: '3001234567' } });
  fireEvent.change(container.querySelector('#email')!, { target: { value: 'owner@burgerhouse.pk' } });
  fireEvent.change(container.querySelector('#address')!, { target: { value: 'House 12, Latifabad Unit 7, Hyderabad' } });
  fireEvent.change(container.querySelector('#name')!, { target: { value: 'Ali Raza' } });
  fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
  fireEvent.click(container.querySelector('#terms')!);
}

const submit = async () => {
  await continueToStep();
  fireEvent.click(screen.getByRole('button', { name: /Start free trial/i }));
};
const renderSignup = () => render(<MemoryRouter><SignupPage /></MemoryRouter>);

describe('Sign-up plan step (monthly onboarding)', () => {
  beforeEach(() => {
    signup.mockReset().mockResolvedValue({ approval_pending: true });
    getConfig.mockReset();
    getPublicPlans.mockReset();
    useWorkspaceStore.setState({ currentUser: undefined, currentWorkspace: undefined });
    clearSignupDraft();
  });
  afterEach(() => cleanup());

  it('shows nothing and sends nothing extra while the control is off', async () => {
    getConfig.mockResolvedValue({ monthly_onboarding_enabled: false, pricing_terms_version: null });
    const { container } = renderSignup();
    await waitFor(() => expect(getConfig).toHaveBeenCalled());
    fillValidForm(container);
    await submit();

    await waitFor(() => expect(signup).toHaveBeenCalled());
    expect(screen.queryByTestId('signup-plan-step')).toBeNull();
    expect(getPublicPlans).not.toHaveBeenCalled();
    // The sign-up's own fields (now with how the restaurant serves, step 3), and nothing about plans.
    expect(Object.keys(signup.mock.calls[0][0]).sort()).toEqual(['address', 'business_name', 'business_type', 'city', 'delivery', 'dine_in', 'email', 'name', 'password', 'phone', 'prep_time', 'takeaway']);
  });

  it('falls back to the plain sign-up when the config cannot be read', async () => {
    getConfig.mockRejectedValue(new Error('offline'));
    const { container } = renderSignup();
    await waitFor(() => expect(getConfig).toHaveBeenCalled());
    fillValidForm(container);
    await submit();
    await waitFor(() => expect(signup).toHaveBeenCalled());
    expect(screen.queryByTestId('signup-plan-step')).toBeNull();
  });

  describe('with the control on', () => {
    beforeEach(() => {
      getConfig.mockResolvedValue({ monthly_onboarding_enabled: true, pricing_terms_version: 'terms-1' });
      getPublicPlans.mockResolvedValue([PLAN, OTHER]);
    });

    it('lists the public plans as radios and names plan, version and price in the consent', async () => {
      const { container } = renderSignup();
      expect(await screen.findByTestId('signup-plan-step')).toBeTruthy();
      fillValidForm(container);
      await continueToStep();
      expect(screen.getAllByRole('radio')).toHaveLength(2);
      expect(screen.getByTestId('plan-price-starter').textContent).toBe('Rs. 5,000 per month');
      expect(screen.getByText('WhatsApp AI assistant')).toBeTruthy();
      expect(screen.queryByLabelText(/I accept the/)).toBeNull();

      fireEvent.click(screen.getByLabelText(/Starter/, { selector: 'input[type="radio"]' }));
      const consent = screen.getByTestId('plan-consent-label').textContent;
      expect(consent).toContain('Starter plan, version 3, at Rs. 5,000 per month');
      expect(document.body.textContent).not.toMatch(/\btax\b|\bVAT\b|\bGST\b/i);
    });

    it('does not submit without a plan or without consent', async () => {
      const { container } = renderSignup();
      await screen.findByTestId('signup-plan-step');
      fillValidForm(container);
      await continueToStep();

      await submit();
      expect((await screen.findByTestId('signup-plan-notice')).textContent).toMatch(/Choose a plan/);
      fireEvent.click(screen.getAllByRole('radio')[0]);
      await submit();
      await waitFor(() => expect(screen.getByTestId('signup-plan-notice').textContent).toMatch(/Accept the plan/));
      expect(signup).not.toHaveBeenCalled();
    });

    it('sends the chosen plan, version, price and consent', async () => {
      const { container } = renderSignup();
      await screen.findByTestId('signup-plan-step');
      fillValidForm(container);
      await continueToStep();
      fireEvent.click(screen.getAllByRole('radio')[0]);
      fireEvent.click(container.querySelector('#plan-consent')!);
      await submit();

      await waitFor(() => expect(signup).toHaveBeenCalled());
      expect(signup.mock.calls[0][0]).toMatchObject({
        plan_slug: 'starter', plan_version: 3, price_minor: 500000, currency: 'PKR', pricing_consent: true, pricing_terms_version: 'terms-1',
      });
    });

    it('when the price changed, refreshes the plans, clears the consent and asks again', async () => {
      const { container } = renderSignup();
      await screen.findByTestId('signup-plan-step');
      fillValidForm(container);
      await continueToStep();
      fireEvent.click(screen.getAllByRole('radio')[0]);
      fireEvent.click(container.querySelector('#plan-consent')!);
      signup.mockRejectedValueOnce(Object.assign(new Error('changed'), { code: 'PLAN_TERMS_CHANGED' }));
      getPublicPlans.mockResolvedValue([{ ...PLAN, version: 4, price: { amount_minor: 600000, currency: 'PKR', interval: 'month' } }, OTHER]);
      await submit();

      expect((await screen.findByTestId('signup-plan-notice')).textContent).toMatch(/price or terms .* changed/i);
      await waitFor(() => expect(screen.getByTestId('plan-price-starter').textContent).toBe('Rs. 6,000 per month'));
      expect((container.querySelector('#plan-consent') as HTMLInputElement).checked).toBe(false);
      expect(screen.getByTestId('plan-consent-label').textContent).toContain('version 4');
    });

    it('is keyboard operable: radios and the consent box are native, labelled inputs reachable in order', async () => {
      const { container } = renderSignup();
      await screen.findByTestId('signup-plan-step');
      fillValidForm(container);
      await continueToStep();
      const radios = screen.getAllByRole('radio') as HTMLInputElement[];
      radios.forEach((r) => expect(r.tabIndex).toBeGreaterThanOrEqual(0));
      expect(radios.every((r) => r.name === 'plan')).toBe(true);
      expect(screen.getByRole('radiogroup', { name: 'Plans' })).toBeTruthy();
      fireEvent.click(radios[1]);
      const box = container.querySelector('#plan-consent') as HTMLInputElement;
      expect(box.labels?.[0]?.textContent).toContain('Growth plan');
    });

    describe('arriving from a pricing card (?plan=slug)', () => {
      const arrive = (query: string) => window.history.replaceState({}, '', '/signup' + query);
      afterEach(() => window.history.replaceState({}, '', '/'));

      it('starts with that plan selected but the consent box still empty, and sends the chosen plan only after consent', async () => {
        arrive('?plan=growth');
        const { container } = renderSignup();
        await screen.findByTestId('signup-plan-step');
        fillValidForm(container);
        await continueToStep();
        const radios = screen.getAllByRole('radio') as HTMLInputElement[];
        expect(radios.find((r) => r.checked)?.closest('label')?.textContent).toContain('Growth');
        expect((document.getElementById('plan-consent') as HTMLInputElement).checked).toBe(false);

      await continueToStep();
        await submit();
        expect((await screen.findByTestId('signup-plan-notice')).textContent).toMatch(/Accept the plan/);
        expect(signup).not.toHaveBeenCalled();
        fireEvent.click(document.getElementById('plan-consent')!);
        await submit();
        await waitFor(() => expect(signup).toHaveBeenCalled());
        expect(signup.mock.calls[0][0]).toMatchObject({ plan_slug: 'growth', plan_version: 1 });
      });

      it('ignores an unknown or malformed plan in the link', async () => {
        arrive('?plan=does-not-exist');
        const first = renderSignup();
        await screen.findByTestId('signup-plan-step');
        fillValidForm(first.container);
        await continueToStep();
        expect((screen.getAllByRole('radio') as HTMLInputElement[]).some((r) => r.checked)).toBe(false);
        cleanup();
        arrive('?plan=%3Cscript%3E');
        clearSignupDraft();
        const second = renderSignup();
        await screen.findByTestId('signup-plan-step');
        fillValidForm(second.container);
        await continueToStep();
        expect((screen.getAllByRole('radio') as HTMLInputElement[]).some((r) => r.checked)).toBe(false);
      });
    });
  });
});
