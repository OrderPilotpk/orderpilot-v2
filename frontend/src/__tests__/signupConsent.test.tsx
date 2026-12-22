// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const signup = vi.fn();
vi.mock('../api/auth.api', () => ({
  authApi: {
    signup: (...args: unknown[]) => signup(...args),
    resendVerification: vi.fn(),
  },
}));

// Monthly onboarding is off by default: the sign-up asks the backend and, being off, shows exactly the form below.
vi.mock('../api/onboarding.api', () => ({
  onboardingApi: { getConfig: () => Promise.resolve({ monthly_onboarding_enabled: false, pricing_terms_version: null }), getPublicPlans: vi.fn() },
}));

import { SignupPage } from '../features/auth/SignupPage';
import { continueToStep, clearSignupDraft } from './signupTestSteps';
import { useWorkspaceStore } from '../store/workspace.store';

function fillValidForm(container: HTMLElement) {
  fireEvent.change(container.querySelector('#businessName')!, { target: { value: 'Burger House Latifabad' } });
  fireEvent.change(container.querySelector('#phone')!, { target: { value: '3001234567' } });
  fireEvent.change(container.querySelector('#email')!, { target: { value: 'owner@burgerhouse.pk' } });
  fireEvent.change(container.querySelector('#address')!, { target: { value: 'House 12, Latifabad Unit 7, Hyderabad' } });
  fireEvent.change(container.querySelector('#name')!, { target: { value: 'Ali Raza' } });
  fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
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

  it('asks in four steps: account, restaurant, how you serve, then plan and terms; never timezone or currency', async () => {
    const { container } = renderSignup();

    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 4');
    for (const id of ['name', 'email', 'password']) expect(container.querySelector(`#${id}`), id).toBeTruthy();
    expect((screen.getByTestId('signup-step-2') as HTMLElement).hidden).toBe(true);
    expect(screen.queryByText(/TIMEZONE/i)).toBeNull();
    expect(screen.queryByText(/CURRENCY/i)).toBeNull();

    fillValidForm(container);
    await continueToStep(2);
    expect(screen.getByTestId('signup-step-title').textContent).toBe('Your restaurant');
    await continueToStep(3);
    expect(screen.getByTestId('signup-step-title').textContent).toBe('How you serve');
    expect(screen.getByLabelText(/Delivery/)).toBeTruthy();
    await continueToStep(4);
    expect(screen.getByTestId('signup-summary').textContent).toContain('Burger House Latifabad');
  });

  it('does not continue from a step with a problem, and says what is missing there', async () => {
    renderSignup();
    fireEvent.click(screen.getByTestId('signup-continue'));
    await waitFor(() => expect(screen.getByText('Please enter a valid email address')).toBeTruthy());
    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 4');
  });

  it('opening hours are set later unless the owner chooses the same hours every day', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep(3);
    expect(container.querySelectorAll('input[type="time"]')).toHaveLength(0);
    fireEvent.click(screen.getByTestId('hours-same').querySelector('input')!);
    expect(container.querySelectorAll('input[type="time"]')).toHaveLength(2);
  });

  it('sends how the restaurant serves and nothing about plans; hours only when chosen', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.change(container.querySelector('#city')!, { target: { value: 'Hyderabad' } });
    fireEvent.change(container.querySelector('#area')!, { target: { value: 'Latifabad' } });
    await continueToStep(3);
    fireEvent.click(screen.getByTestId('serve-dine-in').querySelector('input')!);
    fireEvent.change(container.querySelector('#cuisine')!, { target: { value: 'Desi' } });
    await continueToStep();
    fireEvent.click(container.querySelector('#terms')!);

    fireEvent.click(submitButton());

    await waitFor(() => expect(signup).toHaveBeenCalledTimes(1));
    const payload = signup.mock.calls[0][0];
    expect(payload.business_name).toBe('Burger House Latifabad');
    expect(payload.city).toBe('Hyderabad');
    expect(payload.area).toBe('Latifabad');
    expect(payload.cuisine).toBe('Desi');
    expect(payload).toMatchObject({ delivery: true, takeaway: true, dine_in: true, prep_time: 20 });
    expect(payload.hours).toBeUndefined();
    expect(payload.requested_plan).toBeUndefined();
    expect(payload.timezone).toBeUndefined();
  });

  it('sends the same hours for every day when the owner sets them', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep(3);
    fireEvent.click(screen.getByTestId('hours-same').querySelector('input')!);
    fireEvent.change(container.querySelector('#open-time')!, { target: { value: '11:00' } });
    fireEvent.change(container.querySelector('#close-time')!, { target: { value: '02:00' } });
    await continueToStep();
    fireEvent.click(container.querySelector('#terms')!);
    fireEvent.click(submitButton());

    await waitFor(() => expect(signup).toHaveBeenCalledTimes(1));
    const hours = signup.mock.calls[0][0].hours;
    expect(hours).toHaveLength(7);
    expect(hours[0]).toEqual({ day_of_week: 0, open_time: '11:00', close_time: '02:00', is_closed: false });
  });

  it('a step 3 without any way to serve does not continue', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    await continueToStep(3);
    fireEvent.click(screen.getByTestId('serve-delivery').querySelector('input')!);
    fireEvent.click(screen.getByTestId('serve-takeaway').querySelector('input')!);
    fireEvent.click(screen.getByTestId('signup-continue'));
    await waitFor(() => expect(screen.getByText('Choose at least one way customers get their food.')).toBeTruthy());
    expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 3 of 4');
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

    await waitFor(() => expect(screen.getByTestId('signup-step-count').textContent).toContain('Step 1 of 4'));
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
    expect(screen.getByTestId('signup-next-menu').textContent).toContain('Menu');
    expect(screen.getByText(/free trial/i)).toBeTruthy();
    expect(screen.queryByText(/3-Day/i)).toBeNull();
  });
});
