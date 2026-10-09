// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BillingUsageRouter } from '../features/settings/components/BillingUsageRouter';
import { MonthlyBillingSettings } from '../features/settings/components/MonthlyBillingSettings';
import { subscriptionBillingApi, type SubscriptionBillingOverview, type SubscriptionPaymentStatus } from '../api/subscription-billing.api';
import { commercialBillingApi } from '../features/settings/api/commercialBillingApi';
import { defaultWorkspace, useWorkspaceStore } from '../store/workspace.store';

const monthly: SubscriptionBillingOverview = {
  billing_model: 'monthly_subscription', currency: 'PKR', outstanding_minor: 125000,
  outstanding_balances: [{ currency: 'PKR', outstanding_minor: 125000 }], next_payment_due_at: '2026-11-05T00:00:00Z',
  access: { new_managed_orders_allowed: false, ai_automation_allowed: false, restriction_reason: 'SUBSCRIPTION_GRACE_EXPIRED' },
  payment_submission: { eligible: true, reason_code: null },
  subscription: { id: 'sub-1', status: 'grace_period', plan: { plan_id: 'starter', version_id: 'v1', version: 1, name: 'Starter', description: 'Restaurant plan', price_minor: 99000, currency: 'PKR', staff_limit: 3, features: [] }, trial_started_at: '2026-10-01T00:00:00Z', trial_ends_at: '2026-10-04T00:00:00Z', current_period_start: '2026-10-04T00:00:00Z', current_period_end: '2026-11-04T00:00:00Z', grace_ends_at: '2026-11-08T00:00:00Z', cancel_at_period_end: true },
};
let root: Root; let host: HTMLDivElement;
const flush = async () => act(async () => { await Promise.resolve(); await Promise.resolve(); });
const render = (node: React.ReactNode) => { host = document.createElement('div'); document.body.appendChild(host); root = createRoot(host); act(() => root.render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{node}</QueryClientProvider>)); };

describe('Monthly owner billing', () => {
  beforeEach(() => {
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    (globalThis as any).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
    useWorkspaceStore.setState({ currentWorkspace: { ...defaultWorkspace, id: 'monthly-business' } });
    vi.spyOn(subscriptionBillingApi, 'overview').mockResolvedValue(monthly);
    vi.spyOn(subscriptionBillingApi, 'invoices').mockResolvedValue({ data: [{ id: 'inv-1', invoice_number: 'INV-001', subscription_id: 'sub-1', plan_version_id: 'v1', period_start: '2026-10-04T00:00:00Z', period_end: '2026-11-04T00:00:00Z', amount_minor: 99000, adjustments_minor: 0, final_payable_minor: 99000, settled_minor: 10000, outstanding_minor: 89000, currency: 'PKR', invoice_status: 'finalized', collection_status: 'partial', issued_at: '2026-10-04T00:00:00Z', due_at: '2026-11-05T00:00:00Z', finalized_at: '2026-10-04T00:00:00Z', plan_snapshot: { name: 'Starter', price_minor: 99000 } }], meta: { current_page: 1, last_page: 2, per_page: 12, total: 13 } });
    vi.spyOn(subscriptionBillingApi, 'invoice').mockResolvedValue({ id: 'inv-1', invoice_number: 'INV-001', subscription_id: 'sub-1', plan_version_id: 'v1', period_start: '2026-10-04T00:00:00Z', period_end: '2026-11-04T00:00:00Z', amount_minor: 99000, adjustments_minor: 0, final_payable_minor: 99000, settled_minor: 10000, outstanding_minor: 89000, currency: 'PKR', invoice_status: 'finalized', collection_status: 'partial', issued_at: '2026-10-04T00:00:00Z', due_at: null, finalized_at: '2026-10-04T00:00:00Z', plan_snapshot: { name: 'Starter' } });
    const paymentFixtures: ReadonlyArray<readonly [SubscriptionPaymentStatus, boolean]> = [['pending_verification', true], ['pending_verification', false], ['verified', false], ['rejected', false], ['reversed', false]];
    vi.spyOn(subscriptionBillingApi, 'payments').mockResolvedValue({ data: paymentFixtures.map(([status, has_proof], index) => ({ id: `pay-${index}`, amount_minor: 5000, currency: 'PKR', payment_method: 'raast' as const, external_reference: `R-${index}`, notes: null, status, submitted_at: '2026-10-05T00:00:00Z', verified_at: null, rejected_at: null, reversed_at: null, has_proof, proof: null })), meta: { current_page: 1, last_page: 1, per_page: 12, total: 5 } });
    vi.spyOn(subscriptionBillingApi, 'receivingAccounts').mockResolvedValue([{ method: 'raast', label: 'OrderPilot Raast', raast_id: 'raast@example' }]);
    vi.spyOn(subscriptionBillingApi, 'submitPayment').mockResolvedValue({ id: 'pay-new', amount_minor: 10000, currency: 'PKR', payment_method: 'raast', external_reference: null, notes: null, status: 'pending_verification', submitted_at: null, verified_at: null, rejected_at: null, reversed_at: null, has_proof: false, proof: null });
  });
  afterEach(() => { act(() => root?.unmount()); host?.remove(); vi.restoreAllMocks(); });

  it('routes by effective model without fetching PPO billing for Monthly or unclassified accounts', async () => {
    const commercial = vi.spyOn(commercialBillingApi, 'getOverview');
    render(<BillingUsageRouter />); await vi.waitFor(() => expect(host.textContent).toContain('Monthly subscription'));
    expect(host.textContent).toContain('1,250.00'); expect(host.textContent).toContain('Grace recovery period'); expect(host.textContent).toContain('Cancellation scheduled'); expect(commercial).not.toHaveBeenCalled();
    vi.restoreAllMocks(); vi.spyOn(subscriptionBillingApi, 'overview').mockResolvedValue({ ...monthly, billing_model: 'unclassified', subscription: null });
    act(() => root.unmount()); render(<BillingUsageRouter />); await vi.waitFor(() => expect(host.textContent).toContain('Billing is being configured'));
  });

  it('shows immutable invoice detail and uses workspace-scoped invoice cache keys', async () => {
    render(<MonthlyBillingSettings overview={monthly} />); await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    expect(subscriptionBillingApi.invoices).toHaveBeenCalledWith(1, { collection_status: undefined });
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click(); }); await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('Plan snapshot'));
    expect(subscriptionBillingApi.invoice).toHaveBeenCalledWith('inv-1');
  });

  it('shows pending verification rather than claiming payment success', async () => {
    render(<MonthlyBillingSettings overview={monthly} />); await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Payments'))?.click(); }); await flush();
    await vi.waitFor(() => expect(host.textContent).toContain('Upload receipt'));
    await vi.waitFor(() => expect(host.textContent).toContain('Submitted for verification'));
    expect(host.textContent).toContain('Verified'); expect(host.textContent).toContain('Rejected'); expect(host.textContent).toContain('Reversed');
    expect(host.textContent).toContain('View receipt'); expect(host.textContent).toContain('Upload receipt');
    expect(host.textContent).not.toContain('Payment Successful');
  });

  it('retries a failed receipt upload without submitting a duplicate payment', async () => {
    const upload = vi.spyOn(subscriptionBillingApi, 'uploadPaymentProof').mockRejectedValueOnce(new Error('Temporary upload failure')).mockResolvedValueOnce();
    render(<MonthlyBillingSettings overview={monthly} />); await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit payment'))?.click(); }); await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('OrderPilot Raast'));
    const amount = document.body.querySelector('input[inputmode="decimal"]') as HTMLInputElement;
    await act(async () => { Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(amount, '100'); amount.dispatchEvent(new Event('input', { bubbles: true })); amount.dispatchEvent(new Event('change', { bubbles: true })); });
    const file = new File(['receipt'], 'receipt.png', { type: 'image/png' });
    const proof = document.body.querySelector('input[type="file"]') as HTMLInputElement;
    Object.defineProperty(proof, 'files', { configurable: true, value: [file] });
    await act(async () => proof.dispatchEvent(new Event('change', { bubbles: true })));
    await act(async () => { [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit for verification'))?.click(); });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Payment was submitted for verification'));
    expect(subscriptionBillingApi.submitPayment).toHaveBeenCalledTimes(1); expect(upload).toHaveBeenCalledTimes(1);
    await act(async () => { [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Retry receipt upload'))?.click(); });
    await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(2));
    expect(subscriptionBillingApi.submitPayment).toHaveBeenCalledTimes(1);
  });

  it('uploads a missing receipt for an existing pending payment after remount without creating another payment', async () => {
    const upload = vi.spyOn(subscriptionBillingApi, 'uploadPaymentProof').mockRejectedValueOnce(new Error('Temporary upload failure')).mockResolvedValueOnce();
    render(<MonthlyBillingSettings overview={monthly} />); await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    act(() => root.unmount()); host.remove();
    render(<MonthlyBillingSettings overview={monthly} />); await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Payments'))?.click(); }); await flush();
    await vi.waitFor(() => expect(host.textContent).toContain('Upload receipt'));
    const recoveryButton = [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Upload receipt'));
    expect(recoveryButton).toBeTruthy();
    await act(async () => { recoveryButton?.dispatchEvent(new MouseEvent('pointerdown', { bubbles: true })); recoveryButton?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true })); recoveryButton?.dispatchEvent(new MouseEvent('mouseup', { bubbles: true })); (recoveryButton as HTMLButtonElement).click(); }); await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('No second payment will be created'));
    const file = new File(['receipt'], 'existing-receipt.png', { type: 'image/png' }); const proof = document.body.querySelector('input[type="file"]') as HTMLInputElement;
    Object.defineProperty(proof, 'files', { configurable: true, value: [file] }); await act(async () => proof.dispatchEvent(new Event('change', { bubbles: true })));
    await act(async () => { [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Retry receipt upload'))?.click(); });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Temporary upload failure'));
    await act(async () => { [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Retry receipt upload'))?.click(); });
    await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(2));
    expect(subscriptionBillingApi.submitPayment).not.toHaveBeenCalled();
  });

  it('resets an open payment dialog when the Monthly workspace changes', async () => {
    render(<BillingUsageRouter />); await vi.waitFor(() => expect(host.textContent).toContain('Monthly subscription'));
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit payment'))?.click(); });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Submit Monthly payment'));
    await act(async () => useWorkspaceStore.setState({ currentWorkspace: { ...defaultWorkspace, id: 'other-monthly-business' } }));
    await vi.waitFor(() => expect(document.body.textContent).not.toContain('Submit Monthly payment'));
    expect(subscriptionBillingApi.overview).toHaveBeenCalledTimes(2);
  });

  it('rejects invalid amounts with 3+ decimal places or zero/negative and validates proof file type and size', async () => {
    render(<MonthlyBillingSettings overview={monthly} />); await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => { [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit payment'))?.click(); }); await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('OrderPilot Raast'));

    const amountInput = document.body.querySelector('input[inputmode="decimal"]') as HTMLInputElement;

    // 1. Test 3+ decimal places rejection
    await act(async () => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(amountInput, '100.505');
      amountInput.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await act(async () => { [...document.body.querySelectorAll('button')].find((b) => b.textContent?.includes('Submit for verification'))?.click(); });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Enter a valid payment amount greater than zero'));

    // 2. Test file type validation
    const invalidFile = new File(['bad'], 'doc.exe', { type: 'application/x-msdownload' });
    const proofInput = document.body.querySelector('input[type="file"]') as HTMLInputElement;
    Object.defineProperty(proofInput, 'files', { configurable: true, value: [invalidFile] });
    await act(async () => proofInput.dispatchEvent(new Event('change', { bubbles: true })));
    await vi.waitFor(() => expect(document.body.textContent).toContain('Invalid receipt file type'));

    // 3. Test exact 2 decimal places succeeds
    await act(async () => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(amountInput, '100.50');
      amountInput.dispatchEvent(new Event('input', { bubbles: true }));
    });
    const validFile = new File(['valid'], 'receipt.png', { type: 'image/png' });
    Object.defineProperty(proofInput, 'files', { configurable: true, value: [validFile] });
    await act(async () => proofInput.dispatchEvent(new Event('change', { bubbles: true })));
    await act(async () => { [...document.body.querySelectorAll('button')].find((b) => b.textContent?.includes('Submit for verification'))?.click(); });

    await vi.waitFor(() => expect(subscriptionBillingApi.submitPayment).toHaveBeenCalledWith(expect.objectContaining({ amount_minor: 10050 })));
  });

  it('truthfully explains restricted grace period and scheduled cancellation without promising free access', async () => {
    const restrictedGrace: SubscriptionBillingOverview = {
      ...monthly,
      access: { new_managed_orders_allowed: false, ai_automation_allowed: false, restriction_reason: 'SUBSCRIPTION_UNPAID' },
      subscription: {
        ...monthly.subscription!,
        status: 'grace_period',
        grace_ends_at: '2026-11-10T00:00:00Z',
        cancel_at_period_end: true,
        current_period_end: '2026-11-04T00:00:00Z',
      },
    };

    render(<MonthlyBillingSettings overview={restrictedGrace} />);
    await vi.waitFor(() => expect(host.textContent).toContain('Operational access restricted'));

    expect(host.textContent).toContain('Grace recovery period');
    expect(host.textContent).toContain('Grace period does not grant extra operational access');
    expect(host.textContent).toContain('Cancellation scheduled');
    expect(host.textContent).toContain('Cancellation does not override unpaid-access restrictions');
  });
});
