// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const api = vi.hoisted(() => ({ plans: vi.fn(), pendingPlanChange: vi.fn(), previewPlanChange: vi.fn(), confirmPlanChange: vi.fn(), cancelPlanChange: vi.fn() }));
vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', () => ({ subscriptionBillingAdminApi: api }));
import { PlanChangeDialog } from '../features/superadmin/components/PlanChangeDialog';

afterEach(() => { cleanup(); vi.clearAllMocks(); vi.unstubAllGlobals(); });
const plan = { plan_id: 'plan-2', version_id: 'v-2', version: 1, name: 'Plus', price_minor: 2000, currency: 'PKR', staff_limit: 10, features: {}, plan_active: true, plan_public: true };
const preview = (safe: boolean) => ({ current_plan: { plan_id: 'plan-1', version_id: 'v-1', name: 'Base', price_minor: 1000, currency: 'PKR', staff_limit: 5, features: {} }, target_plan: plan, active_staff: 7, staff_over_target_limit: 0, features_gained: ['ai_bot'], features_lost: [], effective_at: '2026-02-01T00:00:00Z', paid_through: '2026-02-01T00:00:00Z', existing_renewal_invoices: [], payment_claims: [], financially_safe: safe, blocking_reason: safe ? null : 'Existing renewal invoice blocks scheduling.', state_version: 'a'.repeat(64) });

describe('Monthly plan change dialog', () => {
  it('shows server blocker and prevents confirmation', async () => {
    api.plans.mockResolvedValue([plan]); api.pendingPlanChange.mockResolvedValue(null); api.previewPlanChange.mockResolvedValue(preview(false));
    render(<PlanChangeDialog businessId="biz-1" businessName="Cafe" onClose={() => undefined} onComplete={() => undefined} />);
    fireEvent.change(await screen.findByLabelText('Target published plan'), { target: { value: 'v-2' } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview change' }));
    expect(await screen.findByText('Existing renewal invoice blocks scheduling.')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Schedule change' }) as HTMLButtonElement).disabled).toBe(true);
  });
  it('confirms a safe preview through the API and refreshes', async () => {
    api.plans.mockResolvedValue([plan]); api.pendingPlanChange.mockResolvedValueOnce(null).mockResolvedValueOnce({ id: 'change-1', to_version_id: 'v-2', effective_at: '2026-02-01T00:00:00Z', status: 'pending', reason: 'Upgrade' }); api.previewPlanChange.mockResolvedValue(preview(true)); api.confirmPlanChange.mockResolvedValue({ id: 'change-1' });
    vi.stubGlobal('crypto', { randomUUID: () => 'idem-key' }); const onComplete = vi.fn().mockResolvedValue(undefined);
    render(<PlanChangeDialog businessId="biz-1" businessName="Cafe" onClose={() => undefined} onComplete={onComplete} />);
    fireEvent.change(await screen.findByLabelText('Target published plan'), { target: { value: 'v-2' } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview change' }));
    await screen.findByText(/Features gained: ai_bot/);
    fireEvent.change(screen.getByLabelText('Admin reason'), { target: { value: 'Upgrade' } });
    fireEvent.click(screen.getByRole('button', { name: 'Schedule change' }));
    await waitFor(() => expect(api.confirmPlanChange).toHaveBeenCalledWith('biz-1', { target_version_id: 'v-2', reason: 'Upgrade', idempotency_key: 'idem-key', state_version: 'a'.repeat(64) }));
    await waitFor(() => expect(onComplete).toHaveBeenCalled());
  });
});
