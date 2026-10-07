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
});
