// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from '../api/http';
import { superAdminApi } from '../api/superadmin.api';
import { planApi } from '../features/superadmin/finance/plans/planApi';
import { SubscriptionPayments } from '../features/superadmin/finance/subscriptions/SubscriptionPayments';
import { BusinessSubscriptionCard } from '../features/superadmin/finance/subscriptions/BusinessSubscriptionCard';
import { subscriptionApi } from '../features/superadmin/finance/subscriptions/subscriptionApi';
import { servicingStore } from '../features/superadmin/finance/subscriptions/servicingStore';
import { ageOf, mapSubscriptionError, rupeesToMinor } from '../features/superadmin/finance/subscriptions/subscriptionLogic';
import type { PaymentException, SubscriptionInvoice, SubscriptionPayment } from '../features/superadmin/finance/subscriptions/subscriptionTypes';

const click = async (el: Element) => { await act(async () => { fireEvent.click(el); }); };
const type = async (el: Element, value: string) => { await act(async () => { fireEvent.change(el, { target: { value } }); }); };
const wrap = (ui: React.ReactElement) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>
);
const err = (status: number, code: string, message = 'server text') => new ApiError(message, status, code);

const payment = (over: Partial<SubscriptionPayment> = {}): SubscriptionPayment => ({
  id: 'pay-1', invoice_id: 'inv-1', invoice_number: 'OPS-202612-000001', amount_minor: 500000, currency: 'PKR', payment_method: 'bank_transfer', external_reference: 'TRX12345',
  status: 'pending_verification', accepted_plan_version_id: 'v1', accepted_amount_minor: 500000, accepted_at: '2026-12-01T10:00:00Z', submitted_at: '2026-12-01T10:00:00Z',
  verified_at: null, rejected_at: null, reject_reason: null, reversed_at: null, reverse_reason: null, proof: { mime_type: 'image/png', size_bytes: 2048, sha256: 'abcdef0123456789' },
  business_id: 'biz-1', business_name: 'Karahi House', submitted_by_id: 'u1', submitted_by_name: 'Owner One', verified_by_id: null, rejected_by_id: null, reversed_by_id: null,
  verified_amount_minor: null, invoice_amount_minor: 500000, invoice_status: 'open', terms_changed: false, ...over,
});
const invoice = (over: Partial<SubscriptionInvoice> = {}): SubscriptionInvoice => ({
  id: 'inv-1', invoice_number: 'OPS-202612-000001', subscription_id: 's1', kind: 'initial', status: 'open', amount_minor: 500000, currency: 'PKR', plan_version_id: 'v1', plan_name: 'Growth', plan_version: 2,
  expected_period_start: '2026-12-01T00:00:00Z', issued_at: '2026-11-28T00:00:00Z', due_at: '2026-12-01T00:00:00Z', paid_at: null, terms_changed: false, void_reason: null, voided_at: null,
  reversed_at: null, replaced_by_invoice_id: null, payment: null, has_receipt: false, business_id: 'biz-1',
  plan_snapshot: { name: 'Growth', version: 2, price_minor: 500000, currency: 'PKR', interval: 'month', features: [{ key: 'orders', label: 'Orders' }], limits: [{ key: 'staff', label: 'Staff seats', value: 5 }] },
  receiving_accounts: [{ method: 'bank_transfer', label: 'Main account', provider_name: 'HBL', account_title: 'OrderPilot', account_number: '0011223344' }, { method: 'jazzcash', label: 'JC' }], ...over,
});
const exception = (over: Partial<PaymentException> = {}): PaymentException => ({
  id: 'exc-1', business_id: 'biz-1', kind: 'overpayment', amount_minor: 600000, reference_key: 'bank_transfer:TRX999', related_invoice_id: null, related_payment_id: null, status: 'open',
  resolution: null, refund_method: null, refund_reference: null, awaiting_second_administrator: false, reason: 'extra', created_by_id: 'a1', resolved_by_id: null, confirmed_by_id: null,
  resolved_at: null, created_at: '2026-12-02T09:00:00Z', ...over,
});
const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length } });
const catalog = {
  currency: 'PKR', interval: 'month', publication_enabled: true, limits: [],
  features: [
    { key: 'knowledge', label: 'Knowledge and FAQs', class: 'configurable', depends_on: [], plan_selectable: true, always_included: false },
    { key: 'baileys_gateway', label: 'Baileys gateway', class: 'opt_in', depends_on: [], plan_selectable: false, always_included: false },
    { key: 'broadcast', label: 'Broadcast', class: 'unavailable', depends_on: [], plan_selectable: false, always_included: false },
    { key: 'opt_selectable', label: 'Odd opt-in', class: 'opt_in', depends_on: [], plan_selectable: true, always_included: false },
  ],
};

beforeEach(() => {
  (globalThis as { ResizeObserver?: unknown }).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  (URL as unknown as { createObjectURL: () => string }).createObjectURL = () => 'blob:proof';
  (URL as unknown as { revokeObjectURL: () => void }).revokeObjectURL = () => {};
  servicingStore.reset();
  vi.spyOn(subscriptionApi, 'status').mockResolvedValue({ servicing_enabled: true, notices_mode: 'off', onboarding_enabled: false, plan_publication_enabled: false });
  vi.spyOn(subscriptionApi, 'payments').mockResolvedValue(page([payment()]) as never);
  vi.spyOn(subscriptionApi, 'payment').mockResolvedValue(payment());
  vi.spyOn(subscriptionApi, 'invoice').mockResolvedValue(invoice());
  vi.spyOn(subscriptionApi, 'invoices').mockResolvedValue(page([invoice()]) as never);
  vi.spyOn(subscriptionApi, 'exceptions').mockResolvedValue(page([]) as never);
  vi.spyOn(subscriptionApi, 'refunds').mockResolvedValue(page([]) as never);
  vi.spyOn(subscriptionApi, 'grants').mockResolvedValue([]);
  vi.spyOn(planApi, 'catalog').mockResolvedValue(catalog as never);
  vi.spyOn(superAdminApi, 'getBusinessDetail').mockResolvedValue({ plan_access: { monthly_subscription: { covered_until: '2027-01-01T00:00:00Z' } } } as never);
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); servicingStore.reset(); });

async function openDetail() {
  render(wrap(<SubscriptionPayments />));
  await click(await screen.findByTestId('review-payment'));
  return screen.findByTestId('payment-detail');
}

describe('queue', () => {
  it('lists the pending payment with business, invoice, amount, reference, submitter and age', async () => {
    render(wrap(<SubscriptionPayments />));
    const row = await screen.findByTestId('payment-row');
    expect(row.textContent).toContain('Karahi House');
    expect(row.textContent).toContain('OPS-202612-000001');
    expect(row.textContent).toContain('Rs. 5,000');
    expect(row.textContent).toContain('TRX12345');
    expect(row.textContent).toContain('Owner One');
    expect(subscriptionApi.payments).toHaveBeenCalledWith(expect.objectContaining({ status: 'pending_verification' }));
  });

  it('status tabs switch the filter', async () => {
    render(wrap(<SubscriptionPayments />));
    await screen.findByTestId('payment-row');
    await click(screen.getByTestId('status-tab-reversed'));
    await waitFor(() => expect(subscriptionApi.payments).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'reversed' })));
  });

  it('shows an empty state and an error state with retry', async () => {
    vi.mocked(subscriptionApi.payments).mockResolvedValueOnce(page([]) as never);
    const { unmount } = render(wrap(<SubscriptionPayments />));
    expect((await screen.findByTestId('payments-empty')).textContent).toContain('Nothing is waiting');
    unmount();
    vi.mocked(subscriptionApi.payments).mockRejectedValueOnce(err(500, 'X', 'boom'));
    render(wrap(<SubscriptionPayments />));
    expect(await screen.findByTestId('payments-error')).toBeTruthy();
  });
});

describe('detail', () => {
  it('shows invoice snapshot, consent, receiving account and never a storage path', async () => {
    const detail = await openDetail();
    await waitFor(() => expect(within(detail).getByTestId('plan-snapshot').textContent).toContain('Growth v2'));
    expect(within(detail).getByTestId('consent-match')).toBeTruthy();
    const account = within(detail).getByTestId('receiving-account');
    expect(account.textContent).toContain('Main account');
    expect(account.textContent).not.toContain('JC');
    expect(detail.textContent).not.toMatch(/proof_path|proof_disk|storage\//);
  });

  it('flags a consent that does not match the invoice', async () => {
    vi.mocked(subscriptionApi.payment).mockResolvedValue(payment({ accepted_plan_version_id: 'old', terms_changed: true }));
    const detail = await openDetail();
    await waitFor(() => expect(within(detail).getByTestId('consent-mismatch')).toBeTruthy());
  });

  it('streams the proof through the authenticated endpoint and previews it', async () => {
    const proof = vi.spyOn(subscriptionApi, 'proof').mockResolvedValue(new Blob(['x'], { type: 'image/png' }));
    const detail = await openDetail();
    await click(within(detail).getByTestId('view-proof'));
    await waitFor(() => expect(within(detail).getByTestId('proof-preview')).toBeTruthy());
    expect(proof).toHaveBeenCalledWith('pay-1');
  });

  it('reports a proof that cannot be loaded', async () => {
    vi.spyOn(subscriptionApi, 'proof').mockRejectedValue(err(404, 'SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE', 'Payment proof file is unavailable.'));
    const detail = await openDetail();
    await click(within(detail).getByTestId('view-proof'));
    expect((await within(detail).findByTestId('proof-error')).textContent).toContain('Payment proof file is unavailable');
  });
});

describe('verify', () => {
  const openVerify = async () => { const d = await openDetail(); await click(within(d).getByTestId('action-verify')); return screen.findByTestId('verify-dialog'); };

  it('needs the received amount and the funds confirmation; sends minor units and shows the coverage result', async () => {
    const verify = vi.spyOn(subscriptionApi, 'verify').mockResolvedValue(payment({ status: 'verified', verified_amount_minor: 500000 }));
    const dlg = await openVerify();
    const confirm = within(dlg).getByTestId('verify-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await type(within(dlg).getByTestId('verify-amount'), '5,000');
    expect(confirm.disabled).toBe(true);
    await click(within(dlg).getByTestId('verify-confirm-funds'));
    expect(confirm.disabled).toBe(false);
    await click(confirm);
    await waitFor(() => expect(verify).toHaveBeenCalledWith('pay-1', 500000));
    await waitFor(() => expect(screen.getByTestId('period-result')).toBeTruthy());
    expect(screen.getByTestId('period-start').textContent).toContain('2026');
    await waitFor(() => expect(screen.getByTestId('period-end').textContent).toMatch(/Covered until: .*2027/));
    expect(screen.getByTestId('live-status').textContent).toContain('Payment verified');
  });

  it('warns while typing an amount that differs from the invoice', async () => {
    const dlg = await openVerify();
    await type(within(dlg).getByTestId('verify-amount'), '4000');
    expect(within(dlg).getByTestId('verify-amount-help').textContent).toContain('differs from the invoice');
  });

  it('SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH is explained', async () => {
    vi.spyOn(subscriptionApi, 'verify').mockRejectedValue(err(422, 'SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH'));
    const dlg = await openVerify();
    await type(within(dlg).getByTestId('verify-amount'), '4000');
    await click(within(dlg).getByTestId('verify-confirm-funds'));
    await click(within(dlg).getByTestId('verify-confirm'));
    const e = await within(dlg).findByTestId('dialog-error');
    expect(e.getAttribute('data-code')).toBe('SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH');
    expect(e.textContent).toContain('does not match the invoice');
  });

  it('PAYMENT_SAME_ACTOR says a different administrator must verify', async () => {
    vi.spyOn(subscriptionApi, 'verify').mockRejectedValue(err(403, 'PAYMENT_SAME_ACTOR'));
    const dlg = await openVerify();
    expect(dlg.textContent).toContain('Owner One submitted this payment');
    await type(within(dlg).getByTestId('verify-amount'), '5000');
    await click(within(dlg).getByTestId('verify-confirm-funds'));
    await click(within(dlg).getByTestId('verify-confirm'));
    const e = await within(dlg).findByTestId('dialog-error');
    expect(e.textContent).toContain('A different administrator is required');
    expect(e.textContent).toContain('no override');
  });

  it('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION and PAYMENT_REFERENCE_ALREADY_CLAIMED have their own wording', () => {
    expect(mapSubscriptionError(err(409, 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION')).message).toContain('no longer in a state');
    expect(mapSubscriptionError(err(409, 'PAYMENT_REFERENCE_ALREADY_CLAIMED')).message).toContain('already used');
  });

  it('409 SUBSCRIPTION_SERVICING_DISABLED shows the banner and disables every mutating control while reads still work', async () => {
    vi.spyOn(subscriptionApi, 'verify').mockRejectedValue(err(409, 'SUBSCRIPTION_SERVICING_DISABLED'));
    const dlg = await openVerify();
    await type(within(dlg).getByTestId('verify-amount'), '5000');
    await click(within(dlg).getByTestId('verify-confirm-funds'));
    await click(within(dlg).getByTestId('verify-confirm'));
    expect((await screen.findByTestId('dialog-error')).textContent).toContain('switched off');
    expect(screen.getByTestId('servicing-disabled-banner')).toBeTruthy();
    expect((within(dlg).getByTestId('verify-confirm') as HTMLButtonElement).disabled).toBe(true);
    await click(within(dlg).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByTestId('verify-dialog')).toBeNull());
    expect((screen.getByTestId('action-verify') as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByTestId('action-reject') as HTMLButtonElement).disabled).toBe(true);
    // reads still work
    expect(screen.getByTestId('payment-detail').textContent).toContain('TRX12345');
    await click(screen.getByTestId('servicing-recheck'));
    expect(screen.queryByTestId('servicing-disabled-banner')).toBeNull();
  });
});

describe('reject and reverse', () => {
  it('reject requires a reason and sends it', async () => {
    const reject = vi.spyOn(subscriptionApi, 'reject').mockResolvedValue(payment({ status: 'rejected' }));
    const d = await openDetail();
    await click(within(d).getByTestId('action-reject'));
    const dlg = await screen.findByTestId('reject-dialog');
    const confirm = within(dlg).getByTestId('reason-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await type(within(dlg).getByTestId('reason-input'), 'Not in the bank statement');
    await click(confirm);
    await waitFor(() => expect(reject).toHaveBeenCalledWith('pay-1', 'Not in the bank statement'));
    expect((await screen.findByTestId('live-status')).textContent).toContain('Payment rejected');
  });

  it('reverse explains the consequences, requires a reason and sends it', async () => {
    vi.mocked(subscriptionApi.payment).mockResolvedValue(payment({ status: 'verified', verified_at: '2026-12-02T10:00:00Z', verified_amount_minor: 500000 }));
    const reverse = vi.spyOn(subscriptionApi, 'reverse').mockResolvedValue(payment({ status: 'reversed' }));
    const d = await openDetail();
    expect(within(d).queryByTestId('action-verify')).toBeNull();
    await click(within(d).getByTestId('action-reverse'));
    const dlg = await screen.findByTestId('reverse-dialog');
    expect(dlg.textContent).toMatch(/voids the coverage/);
    expect(dlg.textContent).toMatch(/reopens the same invoice/);
    expect(dlg.textContent).not.toMatch(/stands in as the replacement/);
    const confirm = within(dlg).getByTestId('reason-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await type(within(dlg).getByTestId('reason-input'), 'Bank reversed the transfer');
    await click(confirm);
    await waitFor(() => expect(reverse).toHaveBeenCalledWith('pay-1', 'Bank reversed the transfer'));
  });

  it('SUBSCRIPTION_REVERSAL_BLOCKED is shown in the dialog and nothing closes', async () => {
    vi.mocked(subscriptionApi.payment).mockResolvedValue(payment({ status: 'verified' }));
    vi.spyOn(subscriptionApi, 'reverse').mockRejectedValue(err(409, 'SUBSCRIPTION_REVERSAL_BLOCKED'));
    const d = await openDetail();
    await click(within(d).getByTestId('action-reverse'));
    const dlg = await screen.findByTestId('reverse-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Mistake');
    await click(within(dlg).getByTestId('reason-confirm'));
    expect((await within(dlg).findByTestId('dialog-error')).textContent).toContain('already has a payment waiting for verification');
  });
});

describe('exceptions and refunds', () => {
  const openPanel = async () => {
    render(wrap(<SubscriptionPayments />));
    await click(await screen.findByTestId('sub-view-exceptions'));
  };

  it('dismiss needs a reason', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception()]) as never);
    const resolve = vi.spyOn(subscriptionApi, 'resolveException').mockResolvedValue(exception({ status: 'resolved', resolution: 'closed_no_action' }));
    await openPanel();
    await click(await screen.findByTestId('resolve-exception'));
    const dlg = await screen.findByTestId('resolve-dialog');
    const confirm = within(dlg).getByTestId('resolve-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await type(within(dlg).getByTestId('resolve-reason'), 'Customer refunded themselves');
    await click(confirm);
    await waitFor(() => expect(resolve).toHaveBeenCalledWith('exc-1', { resolution: 'dismiss', reason: 'Customer refunded themselves' }));
  });

  it('refund step 1 records method and reference and says a second administrator is required', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception()]) as never);
    const resolve = vi.spyOn(subscriptionApi, 'resolveException').mockResolvedValue(exception({ awaiting_second_administrator: true, refund_method: 'bank_transfer', refund_reference: 'RF1234' }));
    await openPanel();
    await click(await screen.findByTestId('resolve-exception'));
    const dlg = await screen.findByTestId('resolve-dialog');
    await click(within(dlg).getByTestId('resolution-refund'));
    expect(dlg.textContent).toContain('two different administrators');
    await type(within(dlg).getByTestId('refund-reference'), 'RF1234');
    await click(within(dlg).getByTestId('resolve-confirm'));
    await waitFor(() => expect(resolve).toHaveBeenCalledWith('exc-1', { resolution: 'refund', payment_method: 'bank_transfer', reference: 'RF1234' }));
    expect((await screen.findByTestId('exceptions-live')).textContent).toContain('different administrator must confirm');
  });

  it('a duplicate transfer cannot be linked', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception({ kind: 'duplicate_transfer' })]) as never);
    await openPanel();
    await click(await screen.findByTestId('resolve-exception'));
    const dlg = await screen.findByTestId('resolve-dialog');
    expect((within(dlg).getByTestId('resolution-link') as HTMLInputElement).disabled).toBe(true);
  });

  it('link sends the chosen open invoice', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception({ amount_minor: 500000 })]) as never);
    const resolve = vi.spyOn(subscriptionApi, 'resolveException').mockResolvedValue(exception({ status: 'resolved', resolution: 'applied_to_pending_invoice' }));
    await openPanel();
    await click(await screen.findByTestId('resolve-exception'));
    const dlg = await screen.findByTestId('resolve-dialog');
    await click(within(dlg).getByTestId('resolution-link'));
    await waitFor(() => expect(within(dlg).getByTestId('link-invoice').textContent).toContain('OPS-202612-000001'));
    await type(within(dlg).getByTestId('link-invoice'), 'inv-1');
    await click(within(dlg).getByTestId('resolve-confirm'));
    await waitFor(() => expect(resolve).toHaveBeenCalledWith('exc-1', { resolution: 'link', invoice_id: 'inv-1' }));
  });

  it('step 2 shows the recorded refund and PAYMENT_SAME_ACTOR when the requester confirms', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception({ awaiting_second_administrator: true, refund_method: 'bank_transfer', refund_reference: 'RF1234', resolved_by_id: 'a1' })]) as never);
    const confirmRefund = vi.spyOn(subscriptionApi, 'confirmRefund').mockRejectedValueOnce(err(403, 'PAYMENT_SAME_ACTOR'));
    await openPanel();
    expect((await screen.findByTestId('awaiting-badge')).textContent).toContain('Awaiting second administrator');
    expect(screen.queryByTestId('resolve-exception')).toBeNull();
    await click(screen.getByTestId('confirm-refund'));
    const dlg = await screen.findByTestId('confirm-refund-dialog');
    expect(within(dlg).getByTestId('confirm-reference').textContent).toBe('RF1234');
    await click(within(dlg).getByTestId('confirm-refund-submit'));
    expect((await within(dlg).findByTestId('dialog-error')).textContent).toContain('A different administrator is required');
    confirmRefund.mockResolvedValueOnce({ id: 'r1' } as never);
    await click(within(dlg).getByTestId('confirm-refund-submit'));
    await waitFor(() => expect(confirmRefund).toHaveBeenCalledTimes(2));
    expect((await screen.findByTestId('exceptions-live')).textContent).toContain('Refund confirmed');
  });

  it('with servicing off, exception actions are disabled but the list is readable', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception()]) as never);
    vi.mocked(subscriptionApi.status).mockResolvedValue({ servicing_enabled: false, notices_mode: 'off', onboarding_enabled: false, plan_publication_enabled: false });
    servicingStore.markDisabled();
    await openPanel();
    expect((await screen.findByTestId('resolve-exception') as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByTestId('open-exception') as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByTestId('servicing-disabled-banner')).toBeTruthy();
  });
});

const subscription = { state: 'expired' as const, since: '2026-12-01T00:00:00Z', covered_until: '2026-12-31T00:00:00Z', grace_ends_at: null, cancel_at_period_end: false, cancel_effective_at: null, subscription_id: 's1', plan_version_id: 'v1' };

describe('business subscription card', () => {
  it('shows derived state, covered until, plan version and invoices; voids an open invoice with a reason', async () => {
    const voidSpy = vi.spyOn(subscriptionApi, 'voidInvoice').mockResolvedValue(invoice({ status: 'void' }));
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={subscription} />));
    expect(screen.getByTestId('sub-state').textContent).toBe('Expired');
    expect(screen.getByTestId('sub-covered-until').textContent).toContain('2026');
    await waitFor(() => expect(screen.getByTestId('sub-plan-version').textContent).toBe('Growth v2'));
    await click(await screen.findByTestId('void-invoice'));
    const dlg = await screen.findByTestId('void-dialog');
    const confirm = within(dlg).getByTestId('reason-confirm') as HTMLButtonElement;
    await type(within(dlg).getByTestId('reason-input'), 'abc');
    expect(confirm.disabled).toBe(true); // 5 characters minimum
    await type(within(dlg).getByTestId('reason-input'), 'Issued in error');
    await click(confirm);
    await waitFor(() => expect(voidSpy).toHaveBeenCalledWith('inv-1', 'Issued in error'));
  });

  it('SUBSCRIPTION_INVOICE_HAS_LIVE_PAYMENT is explained in the void dialog', async () => {
    vi.spyOn(subscriptionApi, 'voidInvoice').mockRejectedValue(err(409, 'SUBSCRIPTION_INVOICE_HAS_LIVE_PAYMENT'));
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={subscription} />));
    await click(await screen.findByTestId('void-invoice'));
    const dlg = await screen.findByTestId('void-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Issued in error');
    await click(within(dlg).getByTestId('reason-confirm'));
    expect((await within(dlg).findByTestId('dialog-error')).textContent).toContain('Reject that payment first');
  });

  it('issues a reactivation invoice for a lapsed subscription with no open invoice', async () => {
    vi.mocked(subscriptionApi.invoices).mockResolvedValue(page([invoice({ status: 'paid' })]) as never);
    const react = vi.spyOn(subscriptionApi, 'reactivationInvoice').mockResolvedValue(invoice({ kind: 'reactivation', invoice_number: 'OPS-202612-000009' }));
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={subscription} />));
    await click(await screen.findByTestId('issue-reactivation'));
    const dlg = await screen.findByTestId('reactivation-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Customer paid by cash');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(react).toHaveBeenCalledWith('biz-1', 'Customer paid by cash'));
    expect((await screen.findByTestId('subscription-live')).textContent).toContain('OPS-202612-000009');
  });

  it('does not offer reactivation while covered', async () => {
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={{ ...subscription, state: 'active' }} />));
    await screen.findByTestId('invoice-list');
    expect(screen.queryByTestId('issue-reactivation')).toBeNull();
  });

  it('feature selector lists only plan-selectable, non-opt-in features; create needs reason and expiry', async () => {
    const create = vi.spyOn(subscriptionApi, 'createGrant').mockResolvedValue({ id: 'g1', feature_key: 'knowledge', reason: 'Goodwill', expires_at: '2027-02-01T18:59:59Z', granted_by_id: 'a', revoked_at: null, revoke_reason: null, active: true });
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={{ ...subscription, state: 'active' }} />));
    const select = (await screen.findByTestId('grant-feature')) as HTMLSelectElement;
    await waitFor(() => expect(select.options.length).toBeGreaterThan(1));
    const labels = [...select.options].map((o) => o.textContent);
    expect(labels).toContain('Knowledge and FAQs');
    expect(labels).not.toContain('Baileys gateway');
    expect(labels).not.toContain('Broadcast');
    expect(labels).not.toContain('Odd opt-in');
    const submit = screen.getByTestId('grant-submit') as HTMLButtonElement;
    expect(submit.disabled).toBe(true);
    await type(select, 'knowledge');
    await type(screen.getByTestId('grant-expiry'), '2027-02-01');
    expect(submit.disabled).toBe(true);
    await type(screen.getByTestId('grant-reason'), 'Goodwill');
    await click(submit);
    await waitFor(() => expect(create).toHaveBeenCalledWith('biz-1', expect.objectContaining({ feature_key: 'knowledge', reason: 'Goodwill', expires_at: expect.stringContaining('2027-02-0') })));
  });

  it('GRANT_ALREADY_ACTIVE is explained', async () => {
    vi.spyOn(subscriptionApi, 'createGrant').mockRejectedValue(err(409, 'GRANT_ALREADY_ACTIVE'));
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={{ ...subscription, state: 'active' }} />));
    const select = (await screen.findByTestId('grant-feature')) as HTMLSelectElement;
    await waitFor(() => expect(select.options.length).toBeGreaterThan(1));
    await type(select, 'knowledge');
    await type(screen.getByTestId('grant-expiry'), '2027-02-01');
    await type(screen.getByTestId('grant-reason'), 'Goodwill');
    await click(screen.getByTestId('grant-submit'));
    expect((await screen.findByTestId('grant-error')).textContent).toContain('already has an active grant');
  });

  it('revokes an active grant with a reason', async () => {
    vi.mocked(subscriptionApi.grants).mockResolvedValue([{ id: 'g1', feature_key: 'knowledge', reason: 'Goodwill', expires_at: '2099-01-01T00:00:00Z', granted_by_id: 'a', revoked_at: null, revoke_reason: null, active: true }]);
    const revoke = vi.spyOn(subscriptionApi, 'revokeGrant').mockResolvedValue({ id: 'g1' } as never);
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={{ ...subscription, state: 'active' }} />));
    await click(await screen.findByTestId('revoke-grant'));
    const dlg = await screen.findByTestId('revoke-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'No longer needed');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(revoke).toHaveBeenCalledWith('biz-1', 'g1', 'No longer needed'));
  });

  it('with servicing off, void, reactivation, grant and revoke are disabled', async () => {
    vi.mocked(subscriptionApi.grants).mockResolvedValue([{ id: 'g1', feature_key: 'knowledge', reason: 'x', expires_at: '2099-01-01T00:00:00Z', granted_by_id: 'a', revoked_at: null, revoke_reason: null, active: true }]);
    vi.mocked(subscriptionApi.invoices).mockResolvedValue(page([invoice()]) as never);
    vi.mocked(subscriptionApi.status).mockResolvedValue({ servicing_enabled: false, notices_mode: 'off', onboarding_enabled: false, plan_publication_enabled: false });
    servicingStore.markDisabled();
    render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={subscription} />));
    expect((await screen.findByTestId('void-invoice') as HTMLButtonElement).disabled).toBe(true);
    expect((await screen.findByTestId('revoke-grant') as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByTestId('grant-submit') as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByTestId('grant-disabled-note')).toBeTruthy();
    expect(screen.getByTestId('servicing-disabled-banner')).toBeTruthy();
  });
});

describe('servicing availability read up front', () => {
  const statusOff = { servicing_enabled: false, notices_mode: 'off', onboarding_enabled: false, plan_publication_enabled: false };

  it('when the status says servicing is off, the queue explains it and the actions are disabled BEFORE any mutation is attempted', async () => {
    vi.mocked(subscriptionApi.status).mockResolvedValue(statusOff);
    const verify = vi.spyOn(subscriptionApi, 'verify');
    const d = await openDetail();
    expect(await screen.findByTestId('servicing-disabled-banner')).toBeTruthy();
    await waitFor(() => expect((within(d).getByTestId('action-verify') as HTMLButtonElement).disabled).toBe(true));
    expect((within(d).getByTestId('action-reject') as HTMLButtonElement).disabled).toBe(true);
    expect(within(d).getByTestId('actions-disabled-note')).toBeTruthy();
    expect(verify).not.toHaveBeenCalled();
    expect(subscriptionApi.status).toHaveBeenCalled();
  });

  it('when servicing is on nothing is disabled and no banner shows', async () => {
    const d = await openDetail();
    await waitFor(() => expect(subscriptionApi.status).toHaveBeenCalled());
    expect(screen.queryByTestId('servicing-disabled-banner')).toBeNull();
    expect((within(d).getByTestId('action-verify') as HTMLButtonElement).disabled).toBe(false);
  });

  it('Check again re-reads the status and the banner stays while the server still says off', async () => {
    vi.mocked(subscriptionApi.status).mockResolvedValue(statusOff);
    render(wrap(<SubscriptionPayments />));
    await click(await screen.findByTestId('servicing-recheck'));
    await waitFor(() => expect(vi.mocked(subscriptionApi.status).mock.calls.length).toBeGreaterThanOrEqual(2));
    expect(await screen.findByTestId('servicing-disabled-banner')).toBeTruthy();
    vi.mocked(subscriptionApi.status).mockResolvedValue({ ...statusOff, servicing_enabled: true });
    await click(screen.getByTestId('servicing-recheck'));
    await waitFor(() => expect(screen.queryByTestId('servicing-disabled-banner')).toBeNull());
  });

  it('a failed status read changes nothing: the 409 handling stays the backstop', async () => {
    vi.mocked(subscriptionApi.status).mockRejectedValue(err(500, 'SERVER_ERROR'));
    const d = await openDetail();
    await waitFor(() => expect(subscriptionApi.status).toHaveBeenCalled());
    expect(screen.queryByTestId('servicing-disabled-banner')).toBeNull();
    expect((within(d).getByTestId('action-verify') as HTMLButtonElement).disabled).toBe(false);
  });
});

describe('activated coverage and system exceptions', () => {
  const activated = { starts_at: '2027-01-15T09:00:00Z', ends_at: '2027-02-15T09:00:00Z', period_id: 'per-1' };

  it('the queue row and the detail show the period that was actually activated, not the invoiced start', async () => {
    const verified = payment({ status: 'verified', verified_at: '2026-12-02T10:00:00Z', verified_amount_minor: 500000, activated_period: activated });
    vi.mocked(subscriptionApi.payments).mockResolvedValue(page([verified]) as never);
    vi.mocked(subscriptionApi.payment).mockResolvedValue(verified);
    vi.mocked(subscriptionApi.invoice).mockResolvedValue(invoice({ expected_period_start: '2026-12-01T00:00:00Z', status: 'paid' }));
    render(wrap(<SubscriptionPayments />));
    const row = await screen.findByTestId('payment-row');
    expect(row.querySelector('[data-testid="payment-coverage"]')?.textContent).toContain('2027');
    expect(row.querySelector('[data-testid="payment-coverage"]')?.textContent).not.toContain('2026');
    await click(within(row).getByTestId('review-payment'));
    const section = await screen.findByTestId('activated-period');
    expect(section.textContent).toContain('2027');
    expect(section.textContent).toMatch(/actually created/);
    await waitFor(() => expect(screen.getByTestId('invoice-snapshot').textContent).toContain('Invoiced start'));   // the invoice loads after the sheet opens
  });

  it('a payment that is not verified shows no coverage', async () => {
    render(wrap(<SubscriptionPayments />));
    const row = await screen.findByTestId('payment-row');
    expect(row.querySelector('[data-testid="payment-coverage"]')?.textContent).toBe('—');
  });

  it('a payment the system rejected because the subscription cannot be activated points to its exception', async () => {
    const held = payment({ status: 'rejected', rejected_at: '2026-12-03T10:00:00Z', reject_reason: 'cannot_activate', rejection_code: 'cannot_activate', exception: { id: 'exc-9', status: 'open', resolution: null } });
    vi.mocked(subscriptionApi.payments).mockResolvedValue(page([held]) as never);
    vi.mocked(subscriptionApi.payment).mockResolvedValue(held);
    render(wrap(<SubscriptionPayments />));
    expect((await screen.findByTestId('row-exception-note')).textContent).toContain('exception');
    await click(screen.getByTestId('review-payment'));
    const note = await screen.findByTestId('exception-note');
    expect(note.textContent).toContain('can no longer be activated');
    expect(note.textContent).toContain('open');
    expect(screen.getByTestId('payment-history').textContent).toContain('by the system');
    expect(screen.getByTestId('payment-history').textContent).not.toContain('cannot_activate');
  });

  it('the exceptions list shows the automatic kind, still resolvable, and the manual form does not offer it', async () => {
    vi.mocked(subscriptionApi.exceptions).mockResolvedValue(page([exception({ kind: 'payment_not_activatable', related_payment_id: 'pay-1', related_invoice_id: 'inv-1', reason: 'Money was claimed for a subscription that can no longer be activated' })]) as never);
    render(wrap(<SubscriptionPayments />));
    await click(await screen.findByTestId('sub-view-exceptions'));
    const row = await screen.findByTestId('exception-row');
    expect(row.textContent).toContain('Payment for an inactive subscription');
    expect(within(row).getByTestId('system-exception-badge')).toBeTruthy();
    expect((within(row).getByTestId('resolve-exception') as HTMLButtonElement).disabled).toBe(false);
    await click(screen.getByTestId('open-exception'));
    const options = Array.from((await screen.findByTestId('exc-kind')).querySelectorAll('option')).map((o) => (o as HTMLOptionElement).value);
    expect(options).not.toContain('payment_not_activatable');
    expect(options).toContain('overpayment');
  });
});

describe('helpers', () => {
  it('rupeesToMinor accepts at most two decimals', () => {
    expect(rupeesToMinor('5,000')).toBe(500000);
    expect(rupeesToMinor('5000.5')).toBe(500050);
    expect(rupeesToMinor('5000.555')).toBeNull();
    expect(rupeesToMinor('abc')).toBeNull();
  });
  it('ageOf formats minutes, hours and days', () => {
    const now = Date.parse('2026-12-10T00:00:00Z');
    expect(ageOf('2026-12-09T23:30:00Z', now)).toBe('30 min');
    expect(ageOf('2026-12-09T20:00:00Z', now)).toBe('4 h');
    expect(ageOf('2026-12-05T00:00:00Z', now)).toBe('5 d');
  });
  it('no tax wording appears in user-facing messages', () => {
    for (const code of ['SUBSCRIPTION_SERVICING_DISABLED', 'PAYMENT_SAME_ACTOR', 'SUBSCRIPTION_REVERSAL_BLOCKED']) {
      expect(mapSubscriptionError(err(409, code)).message).not.toMatch(/\b(tax|vat|gst|ntn)\b/i);
    }
  });
});
