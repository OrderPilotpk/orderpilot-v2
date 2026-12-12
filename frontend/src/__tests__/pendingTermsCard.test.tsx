// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';

const getPendingTerms = vi.fn();
const acceptPendingTerms = vi.fn();
vi.mock('../api/onboarding.api', () => ({
  onboardingApi: { getPendingTerms: (...a: unknown[]) => getPendingTerms(...a), acceptPendingTerms: (...a: unknown[]) => acceptPendingTerms(...a) },
}));

import { PendingTermsCard } from '../features/auth/PendingTermsCard';

const VIEW = {
  business: { id: 'b1', name: 'Burger House' }, required: true, reason: 'model_changed', fingerprint: 'fp-1', available: true,
  previous: { model: 'monthly_subscription', plan_name: 'Pro', plan_version: 1, price_minor: 750000, currency: 'PKR', trial_days: 14 },
  proposed: { model: 'payg', commission_percent: '2.00', max_fee_minor: 15000, minimum_topup_minor: 90000, currency: 'PKR', trial_days: 14 },
};

describe('PendingTermsCard (fresh consent while waiting for approval)', () => {
  beforeEach(() => { getPendingTerms.mockReset().mockResolvedValue(VIEW); acceptPendingTerms.mockReset().mockResolvedValue({ already_accepted: false, view: { ...VIEW, required: false } }); });
  afterEach(() => cleanup());

  it('shows previous and proposed terms from the server and keeps accept disabled until the box is ticked (never pre-ticked)', async () => {
    render(<PendingTermsCard email="o@x.pk" password="pw" />);
    const proposed = await screen.findByTestId('terms-proposed');
    expect(screen.getByTestId('terms-previous').textContent).toContain('Pro');
    expect(screen.getByTestId('terms-previous').textContent).toContain('Rs. 7,500 per month');
    expect(proposed.textContent).toContain('2.00% commission');
    expect(proposed.textContent).toContain('Rs. 900');
    const box = screen.getByTestId('pending-terms-accept-checkbox') as HTMLInputElement;
    const btn = screen.getByTestId('pending-terms-accept') as HTMLButtonElement;
    expect(box.checked).toBe(false);
    expect(btn.disabled).toBe(true);
    fireEvent.click(btn);
    expect(acceptPendingTerms).not.toHaveBeenCalled();
  });

  it('sends the fingerprint of the terms it showed and then confirms', async () => {
    render(<PendingTermsCard email="o@x.pk" password="pw" />);
    fireEvent.click(await screen.findByTestId('pending-terms-accept-checkbox'));
    fireEvent.click(screen.getByTestId('pending-terms-accept'));
    await waitFor(() => expect(acceptPendingTerms).toHaveBeenCalledWith('o@x.pk', 'pw', 'fp-1', undefined));
    expect((await screen.findByTestId('pending-terms-done')).textContent).toMatch(/recorded/);
    expect(screen.queryByTestId('pending-terms-card')).toBeNull();
  });

  it('when the terms moved again it reloads, asks again and unticks', async () => {
    acceptPendingTerms.mockRejectedValueOnce(Object.assign(new Error('changed'), { code: 'FRESH_CONSENT_STALE' }));
    render(<PendingTermsCard email="o@x.pk" password="pw" />);
    fireEvent.click(await screen.findByTestId('pending-terms-accept-checkbox'));
    getPendingTerms.mockResolvedValueOnce({ ...VIEW, fingerprint: 'fp-2' });
    fireEvent.click(screen.getByTestId('pending-terms-accept'));
    expect((await screen.findByTestId('pending-terms-error')).textContent).toMatch(/changed/);
    await waitFor(() => expect((screen.getByTestId('pending-terms-accept-checkbox') as HTMLInputElement).checked).toBe(false));
    fireEvent.click(screen.getByTestId('pending-terms-accept-checkbox'));
    fireEvent.click(screen.getByTestId('pending-terms-accept'));
    await waitFor(() => expect(acceptPendingTerms).toHaveBeenLastCalledWith('o@x.pk', 'pw', 'fp-2', undefined));
  });

  it('renders nothing when there is nothing to accept or the account is not the owner', async () => {
    getPendingTerms.mockResolvedValueOnce({ ...VIEW, required: false, proposed: null, fingerprint: null });
    const { container, rerender } = render(<PendingTermsCard email="o@x.pk" password="pw" />);
    await waitFor(() => expect(getPendingTerms).toHaveBeenCalled());
    expect(container.textContent).toBe('');
    getPendingTerms.mockRejectedValueOnce(Object.assign(new Error('owner only'), { code: 'OWNER_ONLY' }));
    rerender(<PendingTermsCard email="m@x.pk" password="pw" />);
    await waitFor(() => expect(getPendingTerms).toHaveBeenCalledTimes(2));
    expect(container.textContent).toBe('');
  });

  it('says so when the proposed plan is no longer available and offers no accept button', async () => {
    getPendingTerms.mockResolvedValueOnce({ ...VIEW, available: false });
    render(<PendingTermsCard email="o@x.pk" password="pw" />);
    expect((await screen.findByRole('alert')).textContent).toMatch(/no longer available/);
    expect(screen.queryByTestId('pending-terms-accept')).toBeNull();
  });

  it('asks the owner to choose when several restaurants are waiting, then loads and accepts for that one only', async () => {
    getPendingTerms.mockReset()
      .mockRejectedValueOnce(Object.assign(new Error('choose'), { code: 'BUSINESS_SELECTION_REQUIRED', details: { businesses: [{ id: 'b1', name: 'Burger House' }, { id: 'b2', name: 'Pizza Place' }] } }))
      .mockResolvedValue({ ...VIEW, business: { id: 'b2', name: 'Pizza Place' } });
    render(<PendingTermsCard email="o@x.pk" password="pw" />);
    expect((await screen.findByTestId('pending-terms-choose')).textContent).toContain('Pizza Place');
    expect(screen.queryByTestId('pending-terms-accept')).toBeNull();
    fireEvent.click(screen.getByTestId('pending-choose-b2'));
    await waitFor(() => expect(getPendingTerms).toHaveBeenLastCalledWith('o@x.pk', 'pw', 'b2'));
    fireEvent.click(await screen.findByTestId('pending-terms-accept-checkbox'));
    fireEvent.click(screen.getByTestId('pending-terms-accept'));
    await waitFor(() => expect(acceptPendingTerms).toHaveBeenCalledWith('o@x.pk', 'pw', 'fp-1', 'b2'));
  });
  it('moves focus to the list, then to the chosen restaurant, and Escape or the back button returns to the list', async () => {
    const choose = Object.assign(new Error('choose'), { code: 'BUSINESS_SELECTION_REQUIRED', details: { businesses: [{ id: 'b1', name: 'Burger House' }, { id: 'b2', name: 'Pizza Place' }] } });
    getPendingTerms.mockReset().mockImplementation(async (_e: string, _p: string, id?: string) => { if (!id) throw choose; return { ...VIEW, business: { id, name: 'Pizza Place' } }; });
    render(<PendingTermsCard email="o@x.pk" password="pw" />);
    await screen.findByTestId('pending-terms-choose');
    await waitFor(() => expect(document.activeElement?.id).toBe('pending-choose-heading'));
    fireEvent.click(screen.getByTestId('pending-choose-b2'));
    await screen.findByTestId('pending-terms-card');
    await waitFor(() => expect(document.activeElement?.id).toBe('pending-terms-heading'));
    fireEvent.keyDown(screen.getByTestId('pending-terms-card'), { key: 'Escape' });
    await screen.findByTestId('pending-terms-choose');
    await waitFor(() => expect(document.activeElement?.id).toBe('pending-choose-heading'));
    fireEvent.click(screen.getByTestId('pending-choose-b1'));
    fireEvent.click(await screen.findByTestId('pending-terms-back'));
    await screen.findByTestId('pending-terms-choose');
    expect(acceptPendingTerms).not.toHaveBeenCalled();
    fireEvent.click(screen.getByTestId('pending-choose-b2'));
    fireEvent.click(await screen.findByTestId('pending-terms-accept-checkbox'));
    fireEvent.click(screen.getByTestId('pending-terms-accept'));
    await waitFor(() => expect(document.activeElement?.getAttribute('data-testid')).toBe('pending-terms-done'));
  });
});
