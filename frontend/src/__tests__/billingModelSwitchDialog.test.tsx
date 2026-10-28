// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const api = vi.hoisted(() => ({ plans: vi.fn(), previewModelSwitch: vi.fn(), confirmModelSwitch: vi.fn() }));
const commercial = vi.hoisted(() => ({ reconcilePpoCutoff: vi.fn(), audit: vi.fn() }));
vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', () => ({ subscriptionBillingAdminApi: api }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({ commercialBillingAdminApi: commercial }));
import { BillingModelSwitchDialog } from '../features/superadmin/components/BillingModelSwitchDialog';

afterEach(() => { cleanup(); vi.clearAllMocks(); vi.unstubAllGlobals(); });
beforeEach(() => { commercial.audit.mockResolvedValue({ data: [] }); });
const base = { business_id: 'biz-1', current_model: 'monthly_subscription', target_model: 'pay_per_order',
  business_timezone: 'Asia/Karachi', effective_at: '2026-04-01T00:00:00Z', effective_rule: 'At paid boundary',
  ppo_pricing: { id: 'rate-1', rate_basis_points: 1000, currency: 'PKR' }, ppo_outstanding: [], monthly_outstanding: [],
  state_version: 'a'.repeat(64) };

describe('Billing model switch dialog', () => {
  it('shows the server blocker and disables confirmation', async () => {
    commercial.audit.mockResolvedValue({ data: [{ id: 'audit-1', action: 'billing_model_switch', reason: 'Prior approved change', created_at: '2026-03-01T00:00:00Z' }] });
    api.previewModelSwitch.mockResolvedValue({ ...base, financially_safe: false, blocking_reasons: ['Pending payment claim must be resolved.'] });
    render(<BillingModelSwitchDialog businessId="biz-1" businessName="Cafe" currentModel="monthly_subscription" onClose={() => undefined} onComplete={() => undefined} />);
    fireEvent.click(screen.getByRole('button', { name: 'Preview financial impact' }));
    expect(await screen.findByText('Pending payment claim must be resolved.')).toBeTruthy();
    expect(await screen.findByText(/Prior approved change/)).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Confirm switch' }) as HTMLButtonElement).disabled).toBe(true);
  });
  it('shows a payment reversal cancellation in switch history', async () => {
    commercial.audit.mockResolvedValue({ data: [
      { id: 'audit-2', action: 'billing_model_switch_cancelled', reason: 'Bank reversal', created_at: '2026-03-02T00:00:00Z' },
      { id: 'audit-1', action: 'billing_model_switch', reason: 'Paid boundary', created_at: '2026-03-01T00:00:00Z' },
    ] });
    render(<BillingModelSwitchDialog businessId="biz-1" businessName="Cafe" currentModel="monthly_subscription" onClose={() => undefined} onComplete={() => undefined} />);
    expect(await screen.findByText(/Scheduled switch cancelled after payment reversal/)).toBeTruthy();
    expect(screen.getByText(/Switch confirmed/)).toBeTruthy();
  });
  it('confirms only a safe preview and refreshes business state', async () => {
    api.previewModelSwitch.mockResolvedValue({ ...base, financially_safe: true, blocking_reasons: [] });
    api.confirmModelSwitch.mockResolvedValue({ effective_at: base.effective_at, target_model: 'pay_per_order' });
    vi.stubGlobal('crypto', { randomUUID: () => 'idem-key' });
    const onComplete = vi.fn().mockResolvedValue(undefined);
    render(<BillingModelSwitchDialog businessId="biz-1" businessName="Cafe" currentModel="monthly_subscription" onClose={() => undefined} onComplete={onComplete} />);
    fireEvent.click(screen.getByRole('button', { name: 'Preview financial impact' }));
    await screen.findByText(/PPO pricing: 10.00%/);
    fireEvent.change(screen.getByLabelText('Reason for switching'), { target: { value: 'Owner approved' } });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm switch' }));
    await waitFor(() => expect(api.confirmModelSwitch).toHaveBeenCalledWith('biz-1', { target_model: 'pay_per_order',
      plan_version_id: null, reason: 'Owner approved', idempotency_key: 'idem-key', state_version: base.state_version }));
    await waitFor(() => expect(onComplete).toHaveBeenCalledOnce());
  });
  it('requires reconciliation before confirming an unknown PPO amount', async () => {
    api.plans.mockResolvedValue([{ plan_id: 'plan-1', version_id: 'version-1', version: 1, name: 'Monthly',
      price_minor: 500000, currency: 'PKR', staff_limit: 5, features: {}, plan_active: true, plan_public: true }]);
    api.previewModelSwitch.mockResolvedValueOnce({ ...base, current_model: 'pay_per_order', target_model: 'monthly_subscription',
      effective_at: null, financially_safe: false, blocking_reasons: ['Completed PPO orders have no billing entry.'],
      ppo_cutoff: { period_start: '2026-03-09T00:00:00Z', cutoff_exclusive: '2026-03-11T12:00:00Z',
        candidate_order_ids: ['order-1'], missing_entry_order_ids: ['order-1'], proposed_statement_payable_minor: null } })
      .mockResolvedValueOnce({ ...base, current_model: 'pay_per_order', target_model: 'monthly_subscription',
        effective_at: null, financially_safe: true, blocking_reasons: [],
        ppo_cutoff: { period_start: '2026-03-09T00:00:00Z', cutoff_exclusive: '2026-03-11T12:00:00Z',
          candidate_order_ids: ['order-1'], missing_entry_order_ids: [], proposed_statement_payable_minor: 1000 } });
    commercial.reconcilePpoCutoff.mockResolvedValue({});
    render(<BillingModelSwitchDialog businessId="biz-1" businessName="Cafe" currentModel="pay_per_order" onClose={() => undefined} onComplete={() => undefined} />);
    fireEvent.change(await screen.findByLabelText('Monthly plan'), { target: { value: 'version-1' } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview financial impact' }));
    expect(await screen.findByText('Completed PPO orders have no billing entry.')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Confirm switch' }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByLabelText('Reason for switching'), { target: { value: 'Approved' } });
    fireEvent.click(screen.getByRole('button', { name: 'Reconcile PPO entries' }));
    await screen.findByText('Current PPO segment payable: PKR 10.00');
    expect(commercial.reconcilePpoCutoff).toHaveBeenCalledWith('biz-1', { period_start: '2026-03-09T00:00:00Z',
      cutoff: '2026-03-11T12:00:00Z', reason: 'Approved' });
    expect((screen.getByRole('button', { name: 'Confirm switch' }) as HTMLButtonElement).disabled).toBe(false);
  });
});
