// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { ApproveBusinessModal } from '../features/superadmin/modals/ApproveBusinessModal';
import { AddBusinessModal } from '../features/superadmin/modals/AddBusinessModal';
import { superAdminApi } from '../api/superadmin.api';

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('new-business billing model provisioning UI', () => {
  it('requires an intentional Pay Per Order selection and disables Monthly approval', async () => {
    const onApprove = vi.fn().mockResolvedValue(undefined);
    render(
      <ApproveBusinessModal
        isOpen
        businessName="Pending Cafe"
        onClose={() => undefined}
        onApprove={onApprove}
      />,
    );

    const approveButton = screen.getByRole('button', { name: 'Approve & Activate' });
    expect((approveButton as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByRole('radio', { name: /Monthly Subscription/ }) as HTMLInputElement).disabled).toBe(true);

    fireEvent.click(screen.getByRole('radio', { name: /Pay Per Order/ }));
    expect((approveButton as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(approveButton);

    await waitFor(() => expect(onApprove).toHaveBeenCalledWith('pay_per_order'));
  });

  it('sends the explicit Pay Per Order model in the approval request', async () => {
    vi.stubGlobal('localStorage', {
      getItem: vi.fn().mockReturnValue(null),
      setItem: vi.fn(),
      removeItem: vi.fn(),
      clear: vi.fn(),
    });
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: { id: 'business-1', billing_model: 'pay_per_order' } }),
    });
    vi.stubGlobal('fetch', fetchMock);

    await superAdminApi.approveBusiness('business-1', {
      billing_model: 'pay_per_order',
      trial_days: 3,
    });

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/superadmin/businesses/business-1/approve',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ billing_model: 'pay_per_order', trial_days: 3 }),
      }),
    );
  });

  it('requires PPO for immediate creation and includes it in the payload', () => {
    const onAdd = vi.fn();
    render(<AddBusinessModal isOpen onClose={() => undefined} onAdd={onAdd} />);

    fireEvent.change(screen.getByPlaceholderText('e.g. Royal Sweets & Bakers'), { target: { value: 'Direct Cafe' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. Asad Umar'), { target: { value: 'Direct Owner' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. owner@royalsweets.pk'), { target: { value: 'owner@example.test' } });

    const submit = screen.getByRole('button', { name: 'Onboard & Activate Business' });
    expect((submit as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByRole('radio', { name: /Monthly Subscription/ }) as HTMLInputElement).disabled).toBe(true);

    fireEvent.click(screen.getByRole('radio', { name: /Pay Per Order/ }));
    fireEvent.click(submit);

    expect(onAdd).toHaveBeenCalledWith(expect.objectContaining({
      activate_immediately: true,
      billing_model: 'pay_per_order',
    }));
  });

  it('allows pending creation without sending a premature billing model', () => {
    const onAdd = vi.fn();
    render(<AddBusinessModal isOpen onClose={() => undefined} onAdd={onAdd} />);

    fireEvent.change(screen.getByPlaceholderText('e.g. Royal Sweets & Bakers'), { target: { value: 'Pending Cafe' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. Asad Umar'), { target: { value: 'Pending Owner' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. owner@royalsweets.pk'), { target: { value: 'pending@example.test' } });
    fireEvent.click(screen.getByRole('checkbox', { name: /Approve & Activate/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Create Pending Business' }));

    expect(onAdd).toHaveBeenCalledTimes(1);
    expect(onAdd.mock.calls[0][0]).toMatchObject({ activate_immediately: false });
    expect(onAdd.mock.calls[0][0]).not.toHaveProperty('billing_model');
  });

  it('renders requested Monthly plan, price, version, 14-day trial badge, and submits exact plan_version_id', async () => {
    const onApprove = vi.fn().mockResolvedValue(undefined);
    render(
      <ApproveBusinessModal
        isOpen
        businessName="Monthly Bistro"
        requestedBillingModel="monthly_subscription"
        requestedPlanName="Growth Tier"
        requestedPlanVersion={2}
        requestedPlanPriceMinor={1500000}
        requestedPlanCurrency="PKR"
        requestedPlanVersionId="version-uuid-123"
        isRequestedVersionEligible={true}
        onClose={() => undefined}
        onApprove={onApprove}
      />,
    );

    expect(screen.getByText(/Growth Tier/)).toBeDefined();
    expect(screen.getByText(/v2/)).toBeDefined();
    expect(screen.getByText(/Rs\. 15,000 \/ month/)).toBeDefined();
    expect(screen.getByText(/14-day trial starts on approval\./)).toBeDefined();

    // PPO radio must be disabled for Monthly applicant (no switching)
    expect((screen.getByRole('radio', { name: /^Pay Per Order/ }) as HTMLInputElement).disabled).toBe(true);
    expect((screen.getByRole('radio', { name: /^Monthly Subscription/ }) as HTMLInputElement).checked).toBe(true);

    const approveButton = screen.getByRole('button', { name: 'Approve & Activate' });
    expect((approveButton as HTMLButtonElement).disabled).toBe(false);

    fireEvent.click(approveButton);
    await waitFor(() => {
      expect(onApprove).toHaveBeenCalledWith({
        billing_model: 'monthly_subscription',
        plan_version_id: 'version-uuid-123',
      });
    });
  });

  it('disables approval and displays stale warning when requested Monthly version is ineligible', () => {
    const onApprove = vi.fn();
    render(
      <ApproveBusinessModal
        isOpen
        businessName="Stale Cafe"
        requestedBillingModel="monthly_subscription"
        requestedPlanName="Old Plan"
        requestedPlanVersion={1}
        requestedPlanPriceMinor={500000}
        requestedPlanCurrency="PKR"
        requestedPlanVersionId="version-stale-999"
        isRequestedVersionEligible={false}
        onClose={() => undefined}
        onApprove={onApprove}
      />,
    );

    expect(screen.getByText(/Plan Version Ineligible/)).toBeDefined();
    expect(screen.getByText(/The requested plan version is unpublished, archived, superseded or no longer active\./)).toBeDefined();

    const approveButton = screen.getByRole('button', { name: 'Approve & Activate' });
    expect((approveButton as HTMLButtonElement).disabled).toBe(true);
  });

  it('sends monthly_subscription and plan_version_id without trial_days for monthly approval API call', async () => {
    vi.stubGlobal('localStorage', {
      getItem: vi.fn().mockReturnValue(null),
      setItem: vi.fn(),
      removeItem: vi.fn(),
      clear: vi.fn(),
    });
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: { id: 'business-2', billing_model: 'monthly_subscription' } }),
    });
    vi.stubGlobal('fetch', fetchMock);

    await superAdminApi.approveBusiness('business-2', {
      billing_model: 'monthly_subscription',
      plan_version_id: 'version-uuid-123',
    });

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/superadmin/businesses/business-2/approve',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ billing_model: 'monthly_subscription', plan_version_id: 'version-uuid-123' }),
      }),
    );
  });
});
