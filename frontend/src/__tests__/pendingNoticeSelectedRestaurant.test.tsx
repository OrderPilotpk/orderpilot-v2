// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const auth = vi.hoisted(() => ({ login: vi.fn(), verifyTwoFactor: vi.fn(), resendVerificationEmail: vi.fn() }));
vi.mock('../api/auth.api', () => ({ authApi: auth }));
const getPendingTerms = vi.hoisted(() => vi.fn());
vi.mock('../api/onboarding.api', () => ({ onboardingApi: { getPendingTerms: (...a: unknown[]) => getPendingTerms(...a), acceptPendingTerms: vi.fn() } }));

import { LoginPage } from '../features/auth/LoginPage';

const viewFor = (id: string, name: string) => ({
  business: { id, name }, required: true, reason: 'model_changed', fingerprint: `fp-${id}`, available: true,
  previous: { model: 'monthly_subscription', plan_name: 'Pro', plan_version: 1, price_minor: 750000, currency: 'PKR', trial_days: 14 },
  proposed: { model: 'payg', commission_percent: '2.00', max_fee_minor: 15000, minimum_topup_minor: 90000, currency: 'PKR', trial_days: 14 },
});

describe('the pending-approval notice follows the restaurant being reviewed', () => {
  beforeEach(() => {
    auth.login.mockReset().mockRejectedValue(Object.assign(new Error('Your restaurant registrations are pending SuperAdmin approval. Your free trial will start once an administrator approves each account.'), { code: 'REGISTRATION_PENDING' }));
    getPendingTerms.mockReset().mockImplementation(async (_e: string, _p: string, id?: string) => {
      if (!id) throw Object.assign(new Error('choose'), { code: 'BUSINESS_SELECTION_REQUIRED', details: { businesses: [{ id: 'a', name: 'Alpha' }, { id: 'b', name: 'Bravo' }] } });
      return viewFor(id, id === 'a' ? 'Alpha' : 'Bravo');
    });
  });
  afterEach(() => cleanup());

  it('names no single restaurant while choosing, then the chosen one, and switches when the owner switches', async () => {
    render(<MemoryRouter><LoginPage /></MemoryRouter>);
    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'owner@example.com' } });
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'Password1!' } });
    fireEvent.click(screen.getByRole('button', { name: /^log in$/i }));

    await screen.findByTestId('pending-terms-choose');
    const notice = () => screen.getByTestId('login-notice-text').textContent ?? '';
    expect(notice()).not.toMatch(/Alpha|Bravo/);

    fireEvent.click(screen.getByTestId('pending-choose-a'));
    await screen.findByTestId('pending-terms-card');
    await waitFor(() => expect(notice()).toContain("'Alpha'"));
    expect(notice()).not.toContain('Bravo');

    fireEvent.click(screen.getByTestId('pending-terms-back'));
    await screen.findByTestId('pending-terms-choose');
    await waitFor(() => expect(notice()).not.toMatch(/Alpha|Bravo/));

    fireEvent.click(screen.getByTestId('pending-choose-b'));
    await screen.findByTestId('pending-terms-card');
    await waitFor(() => expect(notice()).toContain("'Bravo'"));
    expect(notice()).not.toContain('Alpha');
  });
});
