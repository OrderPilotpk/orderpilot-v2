// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const auth = vi.hoisted(() => ({
  login: vi.fn(),
  verifyTwoFactor: vi.fn(),
  resendVerificationEmail: vi.fn(),
  forgotPassword: vi.fn(),
  resetPassword: vi.fn(),
  verifyEmail: vi.fn(),
  signup: vi.fn(),
}));
vi.mock('../api/auth.api', () => ({ authApi: auth }));

const workspace = vi.hoisted(() => ({ updateWorkspace: vi.fn() }));
vi.mock('../api/workspace.api', () => ({ workspaceApi: workspace }));

import { LoginPage } from '../features/auth/LoginPage';
import { ForgotPasswordPage } from '../features/auth/ForgotPasswordPage';
import { VerifyEmailPage } from '../features/auth/VerifyEmailPage';
import { SignupPage } from '../features/auth/SignupPage';
import { continueToStep, clearSignupDraft } from './signupTestSteps';
import { OnboardingWizard } from '../features/onboarding/OnboardingWizard';
import { useWorkspaceStore } from '../store/workspace.store';

afterEach(() => cleanup());
beforeEach(() => {
  Object.values(auth).forEach((fn) => fn.mockReset());
  workspace.updateWorkspace.mockReset();
});

const renderAt = (ui: React.ReactElement, url = '/') => render(<MemoryRouter initialEntries={[url]}>{ui}</MemoryRouter>);

describe('Log in', () => {
  it('shows each field error under its field, linked for screen readers, and does not call the server', async () => {
    renderAt(<LoginPage />);
    fireEvent.click(screen.getByRole('button', { name: /^log in$/i }));

    const email = await screen.findByLabelText('Email');
    await waitFor(() => expect(email.getAttribute('aria-invalid')).toBe('true'));
    const errorId = email.getAttribute('aria-describedby')!;
    expect(document.getElementById(errorId)!.textContent).toMatch(/valid business email/i);
    expect(auth.login).not.toHaveBeenCalled();
  });

  it('lets the owner show and hide the password with a named 44px button', () => {
    renderAt(<LoginPage />);
    const password = screen.getByLabelText('Password') as HTMLInputElement;
    expect(password.type).toBe('password');
    const toggle = screen.getByRole('button', { name: 'Show password' });
    expect(toggle.className).toMatch(/\bw-11\b/);
    fireEvent.click(toggle);
    expect(password.type).toBe('text');
    expect(screen.getByRole('button', { name: 'Hide password' })).toBeTruthy();
  });

  it('shows a server error as one message and keeps the form', async () => {
    auth.login.mockRejectedValue(new Error('These credentials do not match our records.'));
    renderAt(<LoginPage />);
    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'owner@burgerbarn.pk' } });
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'Wrong-pass1' } });
    fireEvent.click(screen.getByRole('button', { name: /^log in$/i }));

    const notice = await screen.findByTestId('login-notice');
    expect(notice.getAttribute('role')).toBe('alert');
    expect(notice.textContent).toContain('These credentials do not match our records.');
    expect(screen.getByLabelText('Email')).toBeTruthy();
  });

  it('uses plain words: no "Workspace" jargon and no footnote slogans', () => {
    const { container } = renderAt(<LoginPage />);
    expect(container.textContent).not.toMatch(/workspace/i);
    expect(container.textContent).not.toMatch(/Designed for businesses/i);
  });
});

describe('Sign up', () => {
  it('puts the restaurant name and address errors next to their fields (step 2)', async () => {
    clearSignupDraft();
    const { container } = renderAt(<SignupPage />);
    fireEvent.change(container.querySelector('#name')!, { target: { value: 'Ali Raza' } });
    fireEvent.change(container.querySelector('#email')!, { target: { value: 'owner@burgerhouse.pk' } });
    fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
    fireEvent.change(container.querySelector('#confirmPassword')!, { target: { value: 'Password123!' } });
    await continueToStep(2);
    fireEvent.click(screen.getByTestId('signup-continue'));
    await waitFor(() => expect(screen.getByText('Add your business name.')).toBeTruthy());
    const name = screen.getByLabelText(/Restaurant name/);
    expect(name.getAttribute('aria-invalid')).toBe('true');
    // Described by its help line and its error.
    const described = name.getAttribute('aria-describedby')!.split(' ').map((id) => document.getElementById(id)!.textContent);
    expect(described).toContain('Add your business name.');
    expect(screen.getByText('Add your business address.')).toBeTruthy();
    expect(auth.signup).not.toHaveBeenCalled();
  });

  it('shows no emoji flags, pulsing badges or uppercase labels', () => {
    const { container } = renderAt(<SignupPage />);
    expect(container.textContent).not.toMatch(/[\u{1F1E6}-\u{1F1FF}]/u);
    expect(container.querySelector('.animate-pulse')).toBeNull();
    expect(container.querySelector('.uppercase')).toBeNull();
  });
});

describe('Reset password', () => {
  it('asks for the email, then the code and new password, and says when the code is missing', async () => {
    auth.forgotPassword.mockResolvedValue({ success: true, message: 'sent' });
    renderAt(<ForgotPasswordPage />);
    expect(screen.getByRole('heading', { name: 'Reset your password' })).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'owner@burgerbarn.pk' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send reset code' }));

    expect(await screen.findByRole('heading', { name: 'Choose a new password' })).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Save new password' }));
    expect((await screen.findByTestId('reset-notice')).textContent).toContain('Enter the 6-digit code from the email.');
    expect(auth.resetPassword).not.toHaveBeenCalled();
  });

  it('has a named show/hide control on the new password', async () => {
    renderAt(<ForgotPasswordPage />, '/forgot-password?email=a%40b.pk&code=123456');
    const field = screen.getByLabelText('New password') as HTMLInputElement;
    fireEvent.click(screen.getByRole('button', { name: 'Show password' }));
    expect(field.type).toBe('text');
  });
});

describe('Verify email', () => {
  it('explains an incomplete link and offers a new one', () => {
    renderAt(<VerifyEmailPage />, '/verify-email');
    expect(screen.getByRole('heading', { name: 'This link does not work' })).toBeTruthy();
    expect(screen.getByLabelText('Your email')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Send a new link' })).toBeTruthy();
  });
});

describe('Onboarding', () => {
  beforeEach(() => {
    useWorkspaceStore.setState({
      currentWorkspace: { ...useWorkspaceStore.getState().currentWorkspace, name: '', city: '', area: '', phone: '' },
      currentUser: { ...useWorkspaceStore.getState().currentUser, name: '', phone: '' },
    } as never);
  });

  it('shows honest progress and only asks for what it saves', () => {
    renderAt(<OnboardingWizard />);
    expect(screen.getByTestId('onboarding-progress').textContent).toBe('Step 1 of 2');
    expect(screen.queryByText(/cuisine/i)).toBeNull();
    expect(screen.queryByText(/preparation/i)).toBeNull();
    expect(screen.queryByText(/Ready to assist/i)).toBeNull();
  });

  it('does not continue with empty fields and says what is missing', () => {
    renderAt(<OnboardingWizard />);
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect(screen.getByText('Add your restaurant name.')).toBeTruthy();
    expect(screen.getByText('Add the WhatsApp number customers order on.')).toBeTruthy();
    expect(screen.getByTestId('onboarding-progress').textContent).toBe('Step 1 of 2');
  });

  it('shows the details back and saves the same fields as before', async () => {
    workspace.updateWorkspace.mockResolvedValue({ id: 'b1', name: 'Burger Barn' });
    renderAt(<OnboardingWizard />);
    fireEvent.change(screen.getByLabelText(/Restaurant name/), { target: { value: 'Burger Barn' } });
    fireEvent.change(screen.getByLabelText(/^City/), { target: { value: 'Hyderabad' } });
    fireEvent.change(screen.getByLabelText(/^Area/), { target: { value: 'Latifabad Unit 7' } });
    fireEvent.change(screen.getByLabelText(/WhatsApp number/), { target: { value: '300 1234567' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

    const review = screen.getByTestId('onboarding-review');
    expect(review.textContent).toContain('Burger Barn');
    expect(review.textContent).toContain('Latifabad Unit 7, Hyderabad');
    fireEvent.click(screen.getByRole('button', { name: 'Save and open dashboard' }));
    await waitFor(() => expect(workspace.updateWorkspace).toHaveBeenCalledTimes(1));
    expect(workspace.updateWorkspace).toHaveBeenCalledWith({
      name: 'Burger Barn',
      city: 'Hyderabad',
      area: 'Latifabad Unit 7',
      phone: '+92 300 1234567',
      whatsappPhone: '+92 300 1234567',
      vertical: 'restaurant',
    });
  });
});
