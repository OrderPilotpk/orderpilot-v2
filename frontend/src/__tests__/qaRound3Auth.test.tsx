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
}));
vi.mock('../api/auth.api', () => ({ authApi: auth }));

import { LoginPage } from '../features/auth/LoginPage';
import { ForgotPasswordPage } from '../features/auth/ForgotPasswordPage';

afterEach(() => cleanup());
beforeEach(() => Object.values(auth).forEach((fn) => fn.mockReset()));

const renderAt = (ui: React.ReactElement, url = '/') => render(<MemoryRouter initialEntries={[url]}>{ui}</MemoryRouter>);

describe('Log in: the old server message does not stay next to a new field message', () => {
  it('clears the banner as soon as a new attempt fails the form checks', async () => {
    auth.login.mockRejectedValue(new Error('Invalid email or password.'));
    renderAt(<LoginPage />);

    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'owner@burgerbarn.pk' } });
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'Wrong-pass1' } });
    fireEvent.click(screen.getByRole('button', { name: /^log in$/i }));
    expect((await screen.findByTestId('login-notice')).textContent).toContain('Invalid email or password.');

    // The person empties the email and tries again: only the field message may show.
    fireEvent.change(screen.getByLabelText('Email'), { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: /^log in$/i }));

    await waitFor(() => expect(screen.getByLabelText('Email').getAttribute('aria-invalid')).toBe('true'));
    expect(screen.queryByTestId('login-notice')).toBeNull();
    expect(screen.queryByText('Invalid email or password.')).toBeNull();
    expect(auth.login).toHaveBeenCalledTimes(1);
  });

  it('clears the banner while the person edits a field', async () => {
    auth.login.mockRejectedValue(new Error('Invalid email or password.'));
    renderAt(<LoginPage />);
    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'owner@burgerbarn.pk' } });
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'Wrong-pass1' } });
    fireEvent.click(screen.getByRole('button', { name: /^log in$/i }));
    await screen.findByTestId('login-notice');

    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'Another-pass2' } });
    expect(screen.queryByTestId('login-notice')).toBeNull();
  });
});

describe('Forgot password: the code validity is stated truthfully', () => {
  it('says the code works for 15 minutes, not 60', () => {
    renderAt(<ForgotPasswordPage />, '/forgot-password?email=owner@burgerbarn.pk&code=123456');
    expect(screen.getByText(/The code works for 15 minutes/)).toBeTruthy();
    expect(document.body.textContent).not.toMatch(/60 minutes/);
  });
});
