// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const api = vi.hoisted(() => ({
  previewTrialExtension: vi.fn(),
  confirmTrialExtension: vi.fn(),
}));
vi.mock('../features/superadmin/api/subscriptionBillingAdminApi', () => ({ subscriptionBillingAdminApi: api }));

import { TrialExtensionDialog } from '../features/superadmin/components/TrialExtensionDialog';

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

const preview = (safe: boolean) => ({
  business_id: 'biz-1', subscription_id: 'sub-1', current_trial_started_at: '2026-01-01T00:00:00Z', current_trial_ends_at: '2026-01-15T00:00:00Z',
  proposed_trial_ends_at: '2026-02-01T18:59:59Z', proposed_trial_ends_on: '2026-02-01', business_timezone: 'Asia/Karachi', billing_model: 'monthly_subscription',
  billing_status: { state: 'free_trial', label: 'Free trial' }, access_status: { allowed: true, reason: null }, access_impact: { trial_eligible_through: '2026-02-01T18:59:59Z', business_is_active: true, business_status_will_change: false, explanation: 'Trial access remains subject to policy.' }, amount_due_now_minor: 0, upcoming_amount_minor: 0, currency: 'PKR',
  invoice_impact: {
    current_invoice: { id: 'inv-1', invoice_number: 'SUB-1001', invoice_status: 'finalized', amount_minor: 1000, currency: 'PKR', due_at: '2026-01-15T00:00:00Z', period_start: '2026-01-15T00:00:00Z', period_end: '2026-01-31T19:00:00Z', settled_minor: 0, outstanding_minor: 1000 },
    replacement_invoice: { amount_minor: 964, currency: 'PKR', due_at: '2026-02-01T18:59:59Z', period_start: '2026-02-01T18:59:59Z', period_end: '2026-02-28T19:00:00Z', plan_version_id: 'v-1', policy_version: 'v1_prorated_signup_anchor', policy_explanation: 'V1 prorates the pinned price.', proration: { policy: 'anchored_cycle_seconds_half_up', entitled_seconds: 2332801, full_cycle_seconds: 2419200 } },
    conflicting_invoice: null, invoices_will_be_modified: safe, overlaps_existing_paid_coverage: false, impact: safe ? 'The unpaid invoice will be superseded and replaced.' : 'The current invoice remains unchanged while blocked.',
  },
  proposed_paid_period_start: '2026-02-01T18:59:59Z', proposed_paid_period_end: '2026-03-01T18:59:59Z', proposed_billing_anchor_day: 1,
  financially_safe: safe, blocking_reason: safe ? null : 'Finalized invoice prevents extension.', state_version: 'a'.repeat(64),
});

describe('SuperAdmin trial extension dialog', () => {
  it('shows the authoritative blocked preview and disables confirmation', async () => {
    api.previewTrialExtension.mockResolvedValue(preview(false));
    render(<TrialExtensionDialog businessId="biz-1" businessName="Cafe" onClose={() => undefined} onComplete={() => undefined} />);

    fireEvent.change(screen.getByLabelText('New trial expiry'), { target: { value: '2026-02-01' } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview extension' }));

    expect(await screen.findByText('Finalized invoice prevents extension.')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Confirm extension' }) as HTMLButtonElement).disabled).toBe(true);
    expect(api.previewTrialExtension).toHaveBeenCalledWith('biz-1', '2026-02-01');
  });

  it('confirms only after a safe server preview and refreshes Business 360', async () => {
    api.previewTrialExtension.mockResolvedValue(preview(true));
    api.confirmTrialExtension.mockResolvedValue({ idempotent_replay: false, subscription_id: 'sub-1', trial_ends_at: '2026-02-01T18:59:59Z' });
    const onComplete = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('crypto', { randomUUID: () => 'idem-key' });
    render(<TrialExtensionDialog businessId="biz-1" businessName="Cafe" onClose={() => undefined} onComplete={onComplete} />);

    fireEvent.change(screen.getByLabelText('New trial expiry'), { target: { value: '2026-02-01' } });
    fireEvent.change(screen.getByLabelText('Reason (required)'), { target: { value: 'Approved delay' } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview extension' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Confirm extension' }));

    await waitFor(() => expect(api.confirmTrialExtension).toHaveBeenCalledWith('biz-1', expect.objectContaining({
      new_trial_ends_on: '2026-02-01', reason: 'Approved delay', idempotency_key: 'idem-key', state_version: 'a'.repeat(64),
    })));
    expect(await screen.findByRole('status')).toBeTruthy();
    expect(onComplete).toHaveBeenCalledOnce();
    expect((screen.getByRole('button', { name: 'Confirm extension' }) as HTMLButtonElement).disabled).toBe(true);
  });
});
