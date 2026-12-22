// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const signup = vi.fn();
const checkAvailability = vi.fn();
vi.mock('../api/auth.api', () => ({
  authApi: {
    signup: (...args: unknown[]) => signup(...args),
    checkSignupAvailability: (...args: unknown[]) => checkAvailability(...args),
    resendVerification: vi.fn(),
  },
}));

// Monthly onboarding is off by default: the sign-up asks the backend and, being off, shows exactly the form below.
vi.mock('../api/onboarding.api', () => ({
  onboardingApi: { getConfig: () => Promise.resolve({ monthly_onboarding_enabled: false, pricing_terms_version: null }), getPublicPlans: vi.fn() },
}));

import { SignupPage } from '../features/auth/SignupPage';
import { continueToStep, clearSignupDraft, currentSignupStep } from './signupTestSteps';
import { useWorkspaceStore } from '../store/workspace.store';

function fillValidForm(container: HTMLElement) {
  fireEvent.change(container.querySelector('#businessName')!, { target: { value: 'Burger House Latifabad' } });
  fireEvent.change(container.querySelector('#phone')!, { target: { value: '3001234567' } });
  fireEvent.change(container.querySelector('#email')!, { target: { value: 'owner@burgerhouse.pk' } });
  fireEvent.change(container.querySelector('#address')!, { target: { value: 'House 12, Latifabad Unit 7, Hyderabad' } });
  fireEvent.change(container.querySelector('#name')!, { target: { value: 'Ali Raza' } });
  fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
  fireEvent.change(container.querySelector('#confirmPassword')!, { target: { value: 'Password123!' } });
}

const submitButton = () => screen.getByRole('button', { name: /Start Free Trial/i });

function renderSignup() {
  return render(
    <MemoryRouter>
      <SignupPage />
    </MemoryRouter>
  );
}

describe('SignupPage: one short form, free trial, explicit consent', () => {
  beforeEach(() => {
    signup.mockReset().mockResolvedValue({ approval_pending: true });
    checkAvailability.mockReset().mockImplementation(async (f: { email?: string; phone?: string }) => ({
      ...(f.email ? { email: { available: true } } : {}),
      ...(f.phone ? { phone: { available: true } } : {}),
    }));
    useWorkspaceStore.setState({ currentUser: undefined, currentWorkspace: undefined });
    clearSignupDraft();
  });

  afterEach(() => cleanup());

  it('renders the Terms checkbox initially unchecked', () => {
    const { container } = renderSignup();

    const termsCheckbox = container.querySelector('#terms') as HTMLInputElement;
    expect(termsCheckbox).toBeTruthy();
    expect(termsCheckbox.checked).toBe(false);
  });

  it('does not submit and shows the error while the Terms are not accepted', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep();

    fireEvent.click(submitButton());

    await waitFor(() => {
      expect(screen.getByText('You must agree to the Terms of Service')).toBeTruthy();
    });
    expect(signup).not.toHaveBeenCalled();
  });

  it('does not submit again after the Terms are accepted and then unchecked', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep();
    const terms = container.querySelector('#terms') as HTMLInputElement;

    fireEvent.click(terms);
    expect(terms.checked).toBe(true);
    fireEvent.click(terms);
    expect(terms.checked).toBe(false);
    fireEvent.click(submitButton());

    await waitFor(() => {
      expect(screen.getByText('You must agree to the Terms of Service')).toBeTruthy();
    });
    expect(signup).not.toHaveBeenCalled();
  });

  it('shows no plan prices, only a free trial', () => {
    renderSignup();

    expect(screen.queryByText(/Rs\.\s?9,999/)).toBeNull();
    expect(screen.queryByText(/Starter Plan/i)).toBeNull();
    expect(screen.queryByText(/Business Plan/i)).toBeNull();
    expect(screen.getAllByText(/free trial/i).length).toBeGreaterThan(0);
  });

  it('asks in three steps: account, restaurant, then plan and terms; never hours, timezone or currency', async () => {
    const { container } = renderSignup();

    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 3');
    for (const id of ['name', 'email', 'password']) expect(container.querySelector(`#${id}`), id).toBeTruthy();
    expect((screen.getByTestId('signup-step-2') as HTMLElement).hidden).toBe(true);
    expect(screen.queryByText(/TIMEZONE/i)).toBeNull();
    expect(screen.queryByText(/CURRENCY/i)).toBeNull();
    expect(container.querySelectorAll('input[type="time"]')).toHaveLength(0);

    fillValidForm(container);
    await continueToStep(2);
    expect(screen.getByTestId('signup-step-title').textContent).toBe('Your restaurant');
    await continueToStep(3);
    expect(screen.getByTestId('signup-summary').textContent).toContain('Burger House Latifabad');
  });

  it('does not continue from a step with a problem, and says what is missing there', async () => {
    renderSignup();
    fireEvent.click(screen.getByTestId('signup-continue'));
    await waitFor(() => expect(screen.getByText('Please enter a valid email address')).toBeTruthy());
    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 3');
    expect(checkAvailability).not.toHaveBeenCalled();
  });

  it('names the steps under the progress bar, and says in one line only what the password still needs', async () => {
    const { container } = renderSignup();
    const progress = screen.getByTestId('signup-progress');
    expect(progress.textContent).toContain('Account');
    expect(progress.textContent).toContain('Restaurant');
    expect(screen.getByRole('button', { name: 'Step 1: Your account (current step)' }).getAttribute('aria-current')).toBe('step');

    fireEvent.change(container.querySelector('#password')!, { target: { value: 'urban12' } });
    const missing = await screen.findByTestId('password-missing');
    expect(missing.textContent).toBe('Still needed: 8 or more characters, a capital letter, a symbol (!@#…)');

    fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
    await waitFor(() => expect(screen.queryByTestId('password-missing')).toBeNull());
  });

  it('a confirm password that does not match stops step 1, and the step card has no second title', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.change(container.querySelector('#confirmPassword')!, { target: { value: 'Password123?' } });
    fireEvent.click(screen.getByTestId('signup-continue'));

    await waitFor(() => expect(screen.getByText('The passwords do not match.')).toBeTruthy());
    expect(screen.getByLabelText(/Confirm password/).getAttribute('aria-invalid')).toBe('true');
    expect(currentSignupStep()).toBe(1);
    expect(checkAvailability).not.toHaveBeenCalled();
    expect(screen.getByTestId('signup-step-title').className).toContain('sr-only');

    fireEvent.change(container.querySelector('#confirmPassword')!, { target: { value: '' } });
    fireEvent.click(screen.getByTestId('signup-continue'));
    await waitFor(() => expect(screen.getByText('Type the password again.')).toBeTruthy());

    fireEvent.change(container.querySelector('#confirmPassword')!, { target: { value: 'Password123!' } });
    expect(screen.queryByText('Type the password again.')).toBeNull();
    await continueToStep(2);
  });

  it('an email already registered stops step 1 with the message at the field', async () => {
    checkAvailability.mockResolvedValueOnce({ email: { available: false, message: 'This email address is already registered. Please log in or use another email.' } });
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.click(screen.getByTestId('signup-continue'));

    await waitFor(() => expect(screen.getByText('This email address is already registered. Please log in or use another email.')).toBeTruthy());
    expect(checkAvailability).toHaveBeenCalledWith({ email: 'owner@burgerhouse.pk' });
    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 3');
    expect(container.querySelector('#email')!.getAttribute('aria-invalid')).toBe('true');
  });

  it('a WhatsApp number already registered stops step 2, checked in its +92 form', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep(2);
    checkAvailability.mockResolvedValueOnce({ phone: { available: false, message: 'This WhatsApp phone number is already registered. Please log in or use another number.' } });
    fireEvent.click(screen.getByTestId('signup-continue'));

    await waitFor(() => expect(screen.getByText('This WhatsApp phone number is already registered. Please log in or use another number.')).toBeTruthy());
    expect(checkAvailability).toHaveBeenLastCalledWith({ phone: '+923001234567' });
    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 2 of 3');
  });

  it('asks the server once per value: Back and Continue again do not ask again', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep(2);
    fireEvent.click(screen.getByRole('button', { name: /Back/ }));
    await waitFor(() => expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 3'));
    await continueToStep(2);
    expect(checkAvailability.mock.calls.filter(([f]) => f.email)).toHaveLength(1);
  });

  it('a check that fails (offline) does not block: the sign-up checks again', async () => {
    checkAvailability.mockRejectedValue(new Error('offline'));
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep();
    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 3 of 3');
  });

  it('sends the restaurant and nothing about plans, hours or how it serves (set later in Settings)', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.change(container.querySelector('#city')!, { target: { value: 'Hyderabad' } });
    fireEvent.change(container.querySelector('#area')!, { target: { value: 'Latifabad' } });
    await continueToStep();
    fireEvent.click(container.querySelector('#terms')!);

    fireEvent.click(submitButton());

    await waitFor(() => expect(signup).toHaveBeenCalledTimes(1));
    const payload = signup.mock.calls[0][0];
    expect(payload.business_name).toBe('Burger House Latifabad');
    expect(payload.city).toBe('Hyderabad');
    expect(payload.area).toBe('Latifabad');
    for (const key of ['hours', 'delivery', 'takeaway', 'dine_in', 'cuisine', 'prep_time', 'requested_plan', 'timezone']) {
      expect(payload[key], key).toBeUndefined();
    }
  });

  it('an email the server refuses opens step 1 with the message next to the field', async () => {
    signup.mockRejectedValueOnce(Object.assign(new Error('This email address is already registered.'), {
      details: { email: ['This email address is already registered. Please log in or use another email.'] },
    }));
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep();
    fireEvent.click(container.querySelector('#terms')!);
    fireEvent.click(submitButton());

    await waitFor(() => expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 3'));
    expect(screen.getByText('This email address is already registered. Please log in or use another email.')).toBeTruthy();
  });

  it('keeps what was typed (never the password) when the page is opened again', async () => {
    const first = renderSignup();
    fillValidForm(first.container);
    cleanup();
    const { container } = renderSignup();
    expect((container.querySelector('#name') as HTMLInputElement).value).toBe('Ali Raza');
    expect((container.querySelector('#businessName') as HTMLInputElement).value).toBe('Burger House Latifabad');
    expect((container.querySelector('#password') as HTMLInputElement).value).toBe('');
  });

  it('after a successful request tells the owner the free trial starts on approval', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep();
    fireEvent.click(container.querySelector('#terms')!);

    fireEvent.click(submitButton());

    await waitFor(() => expect(screen.getByText(/Registration Received/i)).toBeTruthy());
    expect(screen.getByTestId('signup-next-setup').textContent).toContain('checklist');
    expect(screen.getByText(/free trial/i)).toBeTruthy();
    expect(screen.queryByText(/3-Day/i)).toBeNull();
  });
});
