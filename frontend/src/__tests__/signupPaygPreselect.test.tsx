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
const getPublicPayg = vi.fn();
vi.mock('../api/onboarding.api', () => ({
  onboardingApi: { getConfig: (...a: unknown[]) => getConfig(...a), getPublicPlans: (...a: unknown[]) => getPublicPlans(...a), getPublicPayg: (...a: unknown[]) => getPublicPayg(...a) },
}));

import { SignupPage } from '../features/auth/SignupPage';
import { continueToStep, clearSignupDraft } from './signupTestSteps';
import { useWorkspaceStore } from '../store/workspace.store';

const PLAN = {
  slug: 'starter', version: 3, name: 'Starter', description: null, price: { amount_minor: 500000, currency: 'PKR', interval: 'month' },
  features: [], limits: [], is_recommended: false, display_order: 1,
};
const PAYG = { model: 'payg', currency: 'PKR', trial_days: 14, commission_basis_points: 500, commission_percent: '5', max_fee_minor: 10000, minimum_topup_minor: 50000, terms_version: 'abc123' };

function fillValidForm(container: HTMLElement) {
  fireEvent.change(container.querySelector('#businessName')!, { target: { value: 'Burger House Latifabad' } });
  fireEvent.change(container.querySelector('#phone')!, { target: { value: '3001234567' } });
  fireEvent.change(container.querySelector('#email')!, { target: { value: 'owner@burgerhouse.pk' } });
  fireEvent.change(container.querySelector('#address')!, { target: { value: 'House 12, Latifabad Unit 7, Hyderabad' } });
  fireEvent.change(container.querySelector('#name')!, { target: { value: 'Ali Raza' } });
  fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
  fireEvent.change(container.querySelector('#confirmPassword')!, { target: { value: 'Password123!' } });
  fireEvent.click(container.querySelector('#terms')!);
}
/** Fills steps 1 to 3 and opens step 4, where the plans are. */
async function openPlanStep() {
  await screen.findByTestId('signup-plan-step');
  fillValidForm(document.body);
  await continueToStep();
}
const submit = () => fireEvent.click(screen.getByRole('button', { name: /Start free trial/i }));
const arrive = (query: string) => window.history.replaceState({}, '', '/signup' + query);
const checkedRadio = () => (screen.getAllByRole('radio') as HTMLInputElement[]).find((r) => r.checked);

describe('Sign-up PAYG option and ?model=payg preselection', () => {
  beforeEach(() => {
    signup.mockReset().mockResolvedValue({ approval_pending: true });
    getConfig.mockReset().mockResolvedValue({ monthly_onboarding_enabled: true, pricing_terms_version: 'terms-1' });
    getPublicPlans.mockReset().mockResolvedValue([PLAN]);
    getPublicPayg.mockReset().mockResolvedValue(PAYG);
    useWorkspaceStore.setState({ currentUser: undefined, currentWorkspace: undefined });
    clearSignupDraft();
  });
  afterEach(() => { cleanup(); window.history.replaceState({}, '', '/'); });

  it('lists PAYG with the backend terms and preselects it for ?model=payg without ticking consent', async () => {
    arrive('?model=payg');
    const { container } = render(<MemoryRouter><SignupPage /></MemoryRouter>);
    await openPlanStep();
    expect(checkedRadio()?.value).toBe('payg');
    expect(screen.getByTestId('payg-terms').textContent).toContain('5% commission');
    expect((container.querySelector('#plan-consent') as HTMLInputElement).checked).toBe(false);

    submit();
    expect((await screen.findByTestId('signup-plan-notice')).textContent).toMatch(/Accept the pay-as-you-go terms/);
    expect(signup).not.toHaveBeenCalled();

    fireEvent.click(container.querySelector('#plan-consent')!);
    submit();
    await waitFor(() => expect(signup).toHaveBeenCalled());
    expect(signup.mock.calls[0][0]).toMatchObject({ commercial_model: 'payg', payg_terms_version: 'abc123', pricing_consent: true, pricing_terms_version: 'terms-1' });
    expect(signup.mock.calls[0][0].plan_slug).toBeUndefined();
  });

  it('selects nothing for ?model=payg when the backend does not list PAYG, and ?plan= wins over ?model=', async () => {
    getPublicPayg.mockResolvedValue(null);
    arrive('?model=payg');
    render(<MemoryRouter><SignupPage /></MemoryRouter>);
    await openPlanStep();
    expect(screen.queryByTestId('plan-option-payg')).toBeNull();
    expect(checkedRadio()).toBeUndefined();
    cleanup();
    clearSignupDraft();

    getPublicPayg.mockResolvedValue(PAYG);
    arrive('?plan=starter&model=payg');
    render(<MemoryRouter><SignupPage /></MemoryRouter>);
    await openPlanStep();
    expect(checkedRadio()?.value).toBe('starter');
  });

  it('still shows the monthly plans when the PAYG read fails, and asks again when the PAYG terms changed', async () => {
    getPublicPayg.mockRejectedValue(new Error('offline'));
    render(<MemoryRouter><SignupPage /></MemoryRouter>);
    await openPlanStep();
    expect(screen.getAllByRole('radio')).toHaveLength(1);
    cleanup();
    clearSignupDraft();

    getPublicPayg.mockReset().mockResolvedValue(PAYG);
    arrive('?model=payg');
    const { container } = render(<MemoryRouter><SignupPage /></MemoryRouter>);
    await openPlanStep();
    fireEvent.click(container.querySelector('#plan-consent')!);
    signup.mockRejectedValueOnce(Object.assign(new Error('changed'), { code: 'PAYG_TERMS_CHANGED' }));
    getPublicPayg.mockResolvedValue({ ...PAYG, commission_percent: '6', terms_version: 'def456' });
    submit();
    expect((await screen.findByTestId('signup-plan-notice')).textContent).toMatch(/changed/i);
    await waitFor(() => expect(screen.getByTestId('payg-terms').textContent).toContain('6% commission'));
    expect((container.querySelector('#plan-consent') as HTMLInputElement).checked).toBe(false);
  });
});
