// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const api = vi.hoisted(() => ({ previewOperationalHold: vi.fn(), confirmOperationalHold: vi.fn() }));
vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', () => ({ subscriptionBillingAdminApi: api }));
import { OperationalHoldDialog } from '../features/superadmin/components/OperationalHoldDialog';

const preview = (safe: boolean, hold = true) => ({
  business_id: 'biz-1', billing_model: 'monthly_subscription', currently_held: !hold,
  previewed_at: '2026-10-29T08:00:00Z', effective_rule: 'Immediately on confirmation',
  proposed_held: hold, current_access: { allowed: !hold, reason_code: hold ? null : 'FINANCIAL_HOLD' },
  proposed_access: { allowed: false, reason_code: hold ? 'MONTHLY_PAYMENT_REQUIRED' : 'BUSINESS_SUSPENDED' },
  current_ai_access: { allowed: !hold, reason_code: hold ? null : 'FINANCIAL_HOLD' },
  proposed_ai_access: { allowed: false, reason_code: hold ? 'MONTHLY_PAYMENT_REQUIRED' : 'BUSINESS_SUSPENDED' },
  security_suspended: !hold, can_confirm: safe,
  blocking_reason: safe ? null : 'There is no managed operational hold to release.', state_version: 'a'.repeat(64),
});

afterEach(() => { cleanup(); vi.clearAllMocks(); vi.unstubAllGlobals(); });

describe('SuperAdmin operational hold dialog', () => {
  it('shows a blocked preview and prevents confirmation', async () => {
    vi.stubGlobal('crypto', { randomUUID: () => 'key-1' });
    api.previewOperationalHold.mockResolvedValue(preview(false));
    render(<OperationalHoldDialog businessId="biz-1" businessName="Cafe" hold onClose={() => undefined} onComplete={() => undefined} />);
    expect(await screen.findByText('There is no managed operational hold to release.')).toBeTruthy();
    fireEvent.change(screen.getByLabelText(/Reason/), { target: { value: 'Review' } });
    expect((screen.getByRole('button', { name: 'Confirm pause' }) as HTMLButtonElement).disabled).toBe(true);
    expect(api.confirmOperationalHold).not.toHaveBeenCalled();
  });

  it('confirms only after preview and reason, then refreshes the parent', async () => {
    vi.stubGlobal('crypto', { randomUUID: () => 'key-1' });
    api.previewOperationalHold.mockResolvedValue(preview(true, false));
    api.confirmOperationalHold.mockResolvedValue({ idempotent_replay: false, held: false, access: { allowed: false, reason_code: 'BUSINESS_SUSPENDED' } });
    const onComplete = vi.fn();
    render(<OperationalHoldDialog businessId="biz-1" businessName="Cafe" hold={false} onClose={() => undefined} onComplete={onComplete} />);
    await screen.findByText('Security suspension remains in place.');
    fireEvent.change(screen.getByLabelText(/Reason/), { target: { value: 'Review complete' } });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm resume' }));
    await waitFor(() => expect(api.confirmOperationalHold).toHaveBeenCalledWith('biz-1', {
      hold: false, reason: 'Review complete', idempotency_key: 'key-1', state_version: 'a'.repeat(64),
    }));
    expect(onComplete).toHaveBeenCalledOnce();
  });

  it('requires a fresh preview after the server rejects stale state', async () => {
    vi.stubGlobal('crypto', { randomUUID: () => 'key-1' });
    api.previewOperationalHold.mockResolvedValue(preview(true));
    api.confirmOperationalHold.mockRejectedValue(new Error('STALE_PREVIEW: Refresh the operational hold preview.'));
    render(<OperationalHoldDialog businessId="biz-1" businessName="Cafe" hold onClose={() => undefined} onComplete={() => undefined} />);
    await screen.findByText(/Immediately on confirmation/);
    fireEvent.change(screen.getByLabelText(/Reason/), { target: { value: 'Review' } });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm pause' }));
    expect(await screen.findByRole('alert')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Confirm pause' }) as HTMLButtonElement).disabled).toBe(true);
  });
});
