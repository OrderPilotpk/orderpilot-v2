// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const getApprovalContext = vi.fn();
vi.mock('../api/onboarding.api', () => ({ onboardingApi: { getApprovalContext: (...a: unknown[]) => getApprovalContext(...a), getConfig: vi.fn() } }));

import { ApproveBusinessDialog } from '../features/superadmin/onboarding/ApproveBusinessDialog';

const CONTEXT = {
  business_id: 'b1', approval_status: 'pending', monthly_onboarding_enabled: true, trial_days: 14, models: ['monthly_subscription', 'payg'],
  requested: { plan_version_id: 'v1', plan_slug: 'starter', name: 'Starter', version: 2, price_minor: 500000, currency: 'PKR', terms_version: 't', consented_at: null, still_available: true },
  plan_options: [
    { plan_id: 'p1', slug: 'starter', visibility: 'public', plan_version_id: 'v1', version: 2, name: 'Starter', price_minor: 500000, currency: 'PKR' },
    { plan_id: 'p2', slug: 'bespoke', visibility: 'private', plan_version_id: 'v2', version: 1, name: 'Bespoke', price_minor: 900000, currency: 'PKR' },
  ],
};

function open(onConfirm = vi.fn(), error: string | null = null) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <ApproveBusinessDialog business={{ id: 'b1', name: 'Burger House' }} onCancel={vi.fn()} onConfirm={onConfirm} error={error} />
    </QueryClientProvider>
  );
  return onConfirm;
}

describe('SuperAdmin approval dialog (model and plan confirmation)', () => {
  beforeEach(() => getApprovalContext.mockReset().mockResolvedValue(CONTEXT));
  afterEach(() => cleanup());

  it('defaults to monthly and the applicant\'s accepted version, and confirms without a reason', async () => {
    const onConfirm = open();
    expect((await screen.findByTestId('requested-plan')).textContent).toContain('Rs. 5,000');
    expect((screen.getByTestId('model-monthly_subscription') as HTMLInputElement).checked).toBe(true);
    expect(screen.queryByTestId('plan-select')).toBeNull();   // the applicant's own choice is simply confirmed, no list to pick from
    expect(screen.queryByTestId('plan-changed-box')).toBeNull();
    expect(document.body.textContent).toMatch(/14-day free trial/);

    fireEvent.click(screen.getByTestId('approve-confirm'));
    expect(onConfirm).toHaveBeenCalledWith({ commercial_model: 'monthly_subscription', plan_version_id: 'v1' });
  });

  it('changing the plan asks for a reason and a re-consent decision, and blocks confirm until a reason is given', async () => {
    const onConfirm = open();
    await screen.findByTestId('requested-plan');
    fireEvent.click(screen.getByTestId('change-plan'));
    fireEvent.change(screen.getByTestId('plan-select'), { target: { value: 'v2' } });

    expect(screen.getByTestId('plan-changed-box').textContent).toContain('Bespoke v1');
    expect((screen.getByTestId('approve-confirm') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByTestId('approve-reason'), { target: { value: 'Agreed on the phone' } });
    fireEvent.click(screen.getByTestId('approve-reconsent'));   // untick
    expect((screen.getByTestId('approve-confirm') as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(screen.getByTestId('approve-confirm'));

    expect(onConfirm).toHaveBeenCalledWith({ commercial_model: 'monthly_subscription', plan_version_id: 'v2', reason: 'Agreed on the phone', reconsent_required: false });
  });

  it('PAYG is an explicit choice and sends no plan', async () => {
    const onConfirm = open();
    await screen.findByTestId('requested-plan');
    fireEvent.click(screen.getByTestId('model-payg'));

    expect(screen.queryByTestId('plan-select')).toBeNull();
    fireEvent.click(screen.getByTestId('approve-confirm'));
    expect(onConfirm).toHaveBeenCalledWith({ commercial_model: 'payg' });
  });

  it('an applicant without a plan must be given one, with a reason', async () => {
    getApprovalContext.mockResolvedValue({ ...CONTEXT, requested: null });
    open();
    expect((await screen.findByTestId('requested-plan')).textContent).toMatch(/did not choose a plan/);
    expect((screen.getByTestId('approve-confirm') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByTestId('plan-select'), { target: { value: 'v1' } });
    fireEvent.change(screen.getByTestId('approve-reason'), { target: { value: 'Chosen on the call' } });
    expect((screen.getByTestId('approve-confirm') as HTMLButtonElement).disabled).toBe(false);
  });

  it('a withdrawn requested version is flagged and nothing is preselected', async () => {
    getApprovalContext.mockResolvedValue({ ...CONTEXT, requested: { ...CONTEXT.requested, still_available: false } });
    open();
    expect((await screen.findByTestId('requested-plan')).textContent).toMatch(/no longer available/);
    expect((screen.getByTestId('plan-select') as HTMLSelectElement).value).toBe('');
  });

  it('shows the server error inline and uses no tax wording', async () => {
    open(vi.fn(), 'That plan version is not available.');
    await screen.findByTestId('requested-plan');
    await waitFor(() => expect(screen.getByTestId('approve-error').textContent).toContain('not available'));
    expect(document.body.textContent).not.toMatch(/\btax\b|\bVAT\b|\bGST\b/i);
  });

  it('says the customer has to accept updated terms while the server reports fresh consent as required', async () => {
    getApprovalContext.mockResolvedValue({ ...CONTEXT, fresh_consent: { required: true, reason: 'terms_updated', previous: null, proposed: null } });
    open();
    expect((await screen.findByTestId('awaiting-customer-consent')).textContent).toMatch(/Waiting for the customer to accept updated terms/);
  });

  it('shows no waiting notice when nothing is outstanding', async () => {
    open();
    await screen.findByTestId('requested-plan');
    expect(screen.queryByTestId('awaiting-customer-consent')).toBeNull();
  });

  it('defaults to the model the customer chose and needs a reason to move a monthly customer to pay-as-you-go', async () => {
    getApprovalContext.mockResolvedValue({ ...CONTEXT, selected_model: 'monthly_subscription' });
    const onConfirm = open();
    await screen.findByTestId('requested-plan');
    expect((screen.getByTestId('model-monthly_subscription') as HTMLInputElement).checked).toBe(true);
    fireEvent.click(screen.getByTestId('model-payg'));
    expect(screen.getByTestId('model-changed-box').textContent).toMatch(/until the customer accepts/);
    expect((screen.getByTestId('approve-confirm') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByTestId('approve-reason'), { target: { value: 'Asked by phone' } });
    fireEvent.click(screen.getByTestId('approve-confirm'));
    expect(onConfirm).toHaveBeenCalledWith({ commercial_model: 'payg', reason: 'Asked by phone', reconsent_required: true });
  });

  it('a customer who chose pay-as-you-go starts on pay-as-you-go and approves without a reason', async () => {
    getApprovalContext.mockResolvedValue({ ...CONTEXT, selected_model: 'payg', requested: null });
    const onConfirm = open();
    await screen.findByTestId('model-payg');
    await waitFor(() => expect((screen.getByTestId('model-payg') as HTMLInputElement).checked).toBe(true));
    expect(screen.queryByTestId('model-changed-box')).toBeNull();
    fireEvent.click(screen.getByTestId('approve-confirm'));
    expect(onConfirm).toHaveBeenCalledWith({ commercial_model: 'payg' });
  });
});
