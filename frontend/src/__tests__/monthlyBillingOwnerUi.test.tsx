// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { ApiError } from '../api/http';
import { useWorkspaceStore } from '../store/workspace.store';
import { walletBillingApi } from '../features/settings/api/walletBillingApi';
import { MonthlyBilling } from '../features/billing/subscription/MonthlyBilling';
import { BillingModeSwitch } from '../features/settings/components/BillingModeSwitch';
import {
  subscriptionBillingApi, describePaymentError, saveBlob, printBlob,
  type OwnerSubscription, type OwnerSubscriptionOverview, type SubscriptionInvoice, type SubscriptionPayment,
} from '../features/billing/subscription/subscriptionBillingApi';

vi.mock('../features/billing/subscription/subscriptionBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/billing/subscription/subscriptionBillingApi')>();
  return {
    ...actual,
    saveBlob: vi.fn(),
    printBlob: vi.fn(),
    subscriptionBillingApi: { getModelTransition: vi.fn(), requestModelTransition: vi.fn(), requestMonthlyTransition: vi.fn(), withdrawModelTransition: vi.fn(), getOverview: vi.fn(), getInvoices: vi.fn(), getPayments: vi.fn(), downloadInvoicePdf: vi.fn(), downloadReceipt: vi.fn(), submitPayment: vi.fn() },
  };
});
vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return { ...actual, walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn(), getTransactions: vi.fn(), getTopUpProof: vi.fn() } };
});
vi.mock('../features/settings/components/WalletBillingSettings', () => ({ WalletBillingSettings: () => <div data-testid="payg-wallet-stub">wallet</div> }));

/** Minimal stand-in for user-event (not a dependency of this project): the same interactions, through fireEvent. */
const userEvent = {
  click: async (el: Element) => { fireEvent.click(el); },
  type: async (el: Element, text: string) => { const input = el as HTMLInputElement; fireEvent.change(input, { target: { value: input.value + text } }); },
  upload: async (el: Element, file: File) => { fireEvent.change(el, { target: { files: [file] } }); },
  keyboard: async (_keys: string) => { fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape', code: 'Escape' }); },
};

const api = vi.mocked(subscriptionBillingApi);
const wallet = vi.mocked(walletBillingApi);

const plan = { plan_id: 'p1', version_id: 'v1', version: 3, name: 'Growth', price_minor: 1500000, currency: 'PKR', interval: 'month' };
const sub = (over: Partial<OwnerSubscription> = {}): OwnerSubscription => ({
  id: 's1', state: 'active', started_at: '2026-11-01T00:00:00+00:00', trial_ends_at: null, covered_until: '2026-12-31T19:00:00+00:00', grace_ends_at: null,
  cancel_at_period_end: false, cancel_effective_at: null, plan, covering_period: { id: 'pe1', starts_at: '2026-11-30T19:00:00+00:00', ends_at: '2026-12-31T19:00:00+00:00', source: 'payment' },
  scheduled_change: null, flags: { invoice_open: false, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false }, ...over,
});
const overview = (s: Partial<OwnerSubscription> | null = {}, ai: OwnerSubscriptionOverview['ai_usage'] = { applies: false, limit: null, used_today: null, remaining: null, resets_at: null, timezone: null }): OwnerSubscriptionOverview =>
  ({ billing_model: 'monthly_subscription', subscription: s === null ? null : sub(s), ai_usage: ai });
const invoice = (over: Partial<SubscriptionInvoice> = {}): SubscriptionInvoice => ({
  id: 'i1', invoice_number: 'INV-0001', kind: 'renewal', status: 'open', amount_minor: 1500000, currency: 'PKR', plan_version_id: 'v1', plan_name: 'Growth', plan_version: 3,
  expected_period_start: '2026-12-31T19:00:00+00:00', issued_at: '2026-12-20T07:00:00+00:00', due_at: '2026-12-31T19:00:00+00:00', paid_at: null, terms_changed: false, void_reason: null, payment: null, has_receipt: false, ...over,
});
const payment = (over: Partial<SubscriptionPayment> = {}): SubscriptionPayment => ({
  id: 'pay1', invoice_id: 'i1', invoice_number: 'INV-0001', amount_minor: 1500000, currency: 'PKR', payment_method: 'bank_transfer', external_reference: 'REF12345', status: 'pending_verification',
  submitted_at: '2026-12-21T07:00:00+00:00', verified_at: null, rejected_at: null, reject_reason: null, reversed_at: null, reverse_reason: null, proof: { mime_type: 'application/pdf', size_bytes: 10 }, ...over,
});
const account = { id: 'acc1', method: 'bank_transfer', label: 'Main', provider_name: 'HBL', account_title: 'OrderPilot Ltd', account_number: '0011223344', iban: null, raast_id: null, instructions: null };

function open(role = 'owner', billingMode: 'monthly' | 'prepaid' | 'weekly' = 'monthly') {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id: 'biz-1', role, access: { billing_mode: billingMode, trial_state: 'none', wallet_state: 'not_applicable', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'x' } }]);
  store.setWorkspace({ id: 'biz-1', name: 'Hub', timezone: 'Asia/Karachi' } as any);
  store.setUser({ role: role as any });
}
function mount(ui: React.ReactElement = <MonthlyBilling />) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);
}
function load(o: OwnerSubscriptionOverview, invoices: SubscriptionInvoice[] = [], payments: SubscriptionPayment[] = []) {
  api.getOverview.mockResolvedValue(o);
  api.getInvoices.mockResolvedValue(invoices);
  api.getPayments.mockResolvedValue(payments);
  wallet.getReceivingAccounts.mockResolvedValue([account as any]);
}

beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); open(); api.getModelTransition.mockResolvedValue({ current_model: 'monthly_subscription', enabled: false, effective_at: null, readiness: null, pending: null }); });
afterEach(() => cleanup());

describe('subscription status card', () => {
  const cases: Array<[Partial<OwnerSubscription>, string, RegExp]> = [
    [{ state: 'trialing', covered_until: '2026-12-15T09:00:00+00:00' }, 'Free trial', /free trial runs until 15 Dec 2026/],
    [{ state: 'active' }, 'Active', /paid until 1 Jan 2027, 12:00 am/],
    [{ state: 'grace', grace_ends_at: '2026-12-24T19:00:00+00:00' }, 'Payment overdue', /pay by 25 Dec 2026, 12:00 am/],
    [{ state: 'expired' }, 'Expired', /plan ended on 1 Jan 2027/],
    [{ state: 'cancelled' }, 'Cancelled', /was cancelled and ended on/],
  ];
  it.each(cases)('renders %j with a text label and plain copy (covered-until in the restaurant time zone)', async (over, label, headline) => {
    load(overview(over));
    mount();
    expect((await screen.findByTestId('subscription-state')).textContent).toContain(label);
    expect(screen.getByTestId('subscription-state-copy').textContent).toMatch(headline);
    expect(screen.getByTestId('plan-name').textContent).toBe('Growth, version 3');
    expect(screen.getByTestId('plan-price').textContent).toContain('Rs. 15,000.00 per month');
  });

  it('says in words what stops when the plan has expired or was cancelled, and what keeps working', async () => {
    for (const state of ['expired', 'cancelled'] as const) {
      cleanup();
      load(overview({ state }));
      mount();
      const copy = (await screen.findByTestId('subscription-state-copy')).textContent!;
      expect(copy).toMatch(/new orders and the AI assistant are stopped/i);
      expect(copy).toMatch(/still sign in/i);
    }
  });

  it('shows the grace deadline and warns before anything stops', async () => {
    load(overview({ state: 'grace', grace_ends_at: '2026-12-24T19:00:00+00:00' }));
    mount();
    expect((await screen.findByTestId('grace-ends')).textContent).toContain('25 Dec 2026');
    expect(screen.getByTestId('subscription-state-copy').textContent).toMatch(/still works for now/);
  });

  it('shows the cancellation and the scheduled plan change notices', async () => {
    load(overview({ cancel_at_period_end: true, scheduled_change: { plan: { ...plan, name: 'Starter', version: 1, price_minor: 800000 }, effective_period_start: '2027-01-01T00:00:00+00:00' } }));
    mount();
    expect((await screen.findByTestId('cancel-notice')).textContent).toMatch(/will end on 1 Jan 2027.*not renew/);
    expect(screen.getByTestId('scheduled-change-notice').textContent).toMatch(/Starter, version 1 at Rs\. 8,000\.00 per month/);
  });

  it('handles a restaurant with no subscription row yet, without inventing one', async () => {
    load(overview(null));
    mount();
    expect(await screen.findByTestId('no-subscription')).toBeTruthy();
    expect(screen.queryByTestId('subscription-status-card')).toBeNull();
  });

  it('has the state announced politely (aria-live) and no tax wording anywhere', async () => {
    load(overview({ state: 'grace', grace_ends_at: '2026-12-24T19:00:00+00:00' }), [invoice()], [payment()]);
    mount();
    const region = await screen.findByTestId('subscription-state-copy');
    expect(region.getAttribute('aria-live')).toBe('polite');
    expect(document.body.textContent).not.toMatch(/\btax\b|VAT|GST|FBR|NTN/i);
  });
});

describe('AI usage indicator', () => {
  it('shows consumed, limit and when it resets, in the restaurant time zone', async () => {
    load(overview({}, { applies: true, limit: 100, used_today: 40, remaining: 60, resets_at: '2026-12-20T19:00:00+00:00', timezone: 'Asia/Karachi' }));
    mount();
    expect((await screen.findByTestId('ai-usage-text')).textContent).toMatch(/40 of 100 AI replies used today/);
    const bar = screen.getByRole('progressbar', { name: 'AI replies used today' });
    expect(bar.getAttribute('aria-valuenow')).toBe('40');
    expect(screen.getByTestId('ai-usage-card').textContent).toMatch(/starts again at 21 Dec 2026, 12:00 am/);
  });

  it('says the limit is reached in words', async () => {
    load(overview({}, { applies: true, limit: 50, used_today: 50, remaining: 0, resets_at: '2026-12-20T19:00:00+00:00', timezone: 'Asia/Karachi' }));
    mount();
    expect((await screen.findByTestId('ai-usage-card')).textContent).toMatch(/reached today.s limit/);
  });

  it('shows nothing about AI (and never "unlimited") when no daily limit applies', async () => {
    load(overview({}, { applies: false, limit: null, used_today: null, remaining: null, resets_at: null, timezone: null }));
    mount();
    await screen.findByTestId('subscription-status-card');
    expect(screen.queryByTestId('ai-usage-card')).toBeNull();
    expect(document.body.textContent).not.toMatch(/unlimited/i);
  });
});

describe('invoices, receipts and payments', () => {
  it('shows the open invoice and downloads its PDF', async () => {
    load(overview(), [invoice()]);
    api.downloadInvoicePdf.mockResolvedValue(new Blob(['x']));
    mount();
    const card = await screen.findByTestId('open-invoice-card');
    expect(within(card).getByTestId('open-invoice-number').textContent).toBe('INV-0001');
    expect(within(card).getByTestId('open-invoice-amount').textContent).toBe('Rs. 15,000.00');
    await userEvent.click(within(card).getByTestId('download-open-invoice'));
    await waitFor(() => expect(api.downloadInvoicePdf).toHaveBeenCalledWith('i1'));
    expect(vi.mocked(saveBlob)).toHaveBeenCalledWith(expect.any(Blob), 'invoice-INV-0001.pdf');
  });

  it('says so when there is no open invoice', async () => {
    load(overview(), [invoice({ status: 'paid', paid_at: '2026-11-02T00:00:00+00:00' })]);
    mount();
    expect(await screen.findByTestId('no-open-invoice')).toBeTruthy();
    expect(screen.queryByTestId('pay-invoice')).toBeNull();
  });

  it('lists the history with the receipt only for a verified payment and the actually activated period', async () => {
    const paid = invoice({ id: 'i0', invoice_number: 'INV-0000', status: 'paid', kind: 'initial', payment: { id: 'pay0', status: 'verified' }, has_receipt: true });
    load(overview(), [invoice(), paid, invoice({ id: 'i9', invoice_number: 'INV-0009', status: 'void', void_reason: 'replaced' })], [
      payment({ id: 'pay0', invoice_id: 'i0', invoice_number: 'INV-0000', status: 'verified', activated_period: { starts_at: '2026-11-30T19:00:00+00:00', ends_at: '2026-12-31T19:00:00+00:00' } }),
    ]);
    api.downloadReceipt.mockResolvedValue(new Blob(['r']));
    mount();
    const row = await screen.findByTestId('invoice-row-INV-0000');
    expect(within(row).getByTestId('invoice-period').textContent).toBe('1 Dec 2026 to 1 Jan 2027');
    expect(within(row).getByText('Paid')).toBeTruthy();
    expect(screen.queryByTestId('download-receipt-INV-0001')).toBeNull();
    expect(screen.queryByTestId('download-receipt-INV-0009')).toBeNull();
    await userEvent.click(screen.getByTestId('download-receipt-INV-0000'));
    await waitFor(() => expect(api.downloadReceipt).toHaveBeenCalledWith('pay0'));
    expect(vi.mocked(saveBlob)).toHaveBeenCalledWith(expect.any(Blob), 'receipt-INV-0000.pdf');
    expect(screen.getByTestId('download-receipt-INV-0000').textContent!.trim()).toBe('Payment receipt');
  });

  it('tells the owner when a download fails', async () => {
    load(overview(), [invoice()]);
    api.downloadInvoicePdf.mockRejectedValue(new Error('x'));
    mount();
    await userEvent.click(await screen.findByTestId('download-open-invoice'));
    expect((await screen.findByTestId('download-error')).textContent).toMatch(/could not be downloaded/);
  });

  it('shows every payment status as text with its reason, not only a colour', async () => {
    load(overview(), [], [
      payment({ id: 'a', status: 'pending_verification' }), payment({ id: 'b', status: 'verified' }),
      payment({ id: 'c', status: 'rejected', reject_reason: 'Amount not received' }), payment({ id: 'd', status: 'reversed' }),
    ]);
    mount();
    const table = await screen.findByTestId('payment-history');
    for (const label of ['Pending verification', 'Verified', 'Rejected', 'Reversed']) expect(within(table).getByText(label)).toBeTruthy();
    expect(table.textContent).toMatch(/Reason: Amount not received/);
    expect(table.textContent).toMatch(/reversed and no longer counts/);
  });
});

describe('roles and states never hide the pay action', () => {
  it.each(['trialing', 'active', 'grace', 'expired', 'cancelled'] as const)('the owner can pay in the %s state', async (state) => {
    load(overview({ state }), [invoice()]);
    mount();
    expect(await screen.findByTestId('pay-invoice')).toBeTruthy();
    expect(screen.getByTestId('download-open-invoice')).toBeTruthy();
  });

  it('a manager sees everything read-only: no pay button, but can download', async () => {
    open('manager');
    load(overview({ state: 'grace', grace_ends_at: '2026-12-24T19:00:00+00:00' }), [invoice()]);
    mount();
    expect(await screen.findByTestId('manager-readonly')).toBeTruthy();
    expect(screen.queryByTestId('pay-invoice')).toBeNull();
    expect(screen.getByTestId('download-open-invoice')).toBeTruthy();
    expect(wallet.getReceivingAccounts).not.toHaveBeenCalled();
  });

  it('after a payment is submitted the pay action is replaced by a polite pending notice', async () => {
    load(overview({ flags: { invoice_open: true, payment_pending: true, cancel_at_period_end: false, in_grace: false, access_inactive: false } }), [invoice({ payment: { id: 'pay1', status: 'pending_verification' } })], [payment()]);
    mount();
    const notice = await screen.findByTestId('payment-pending-notice');
    expect(notice.getAttribute('aria-live')).toBe('polite');
    expect(notice.textContent).toMatch(/waiting to be verified/);
    expect(screen.queryByTestId('pay-invoice')).toBeNull();
  });
});

describe('servicing availability', () => {
  it('when the server reports servicing off, Pay is disabled and explained up front while reading and downloading still work', async () => {
    load({ ...overview({ state: 'grace' }), servicing: { enabled: false } }, [invoice()]);
    mount();
    const pay = (await screen.findByTestId('pay-invoice')) as HTMLButtonElement;
    expect(pay.disabled).toBe(true);
    expect(screen.getByTestId('servicing-off-notice').textContent).toMatch(/temporarily unavailable/);
    expect((screen.getByTestId('download-open-invoice') as HTMLButtonElement).disabled).toBe(false);
    expect(screen.getByTestId('open-invoice-amount')).toBeTruthy();
    fireEvent.click(pay);
    expect(screen.queryByTestId('pay-invoice-dialog')).toBeNull();
  });

  it('when servicing is on, or an older server omits the flag, Pay stays enabled and no notice shows', async () => {
    load({ ...overview({ state: 'active' }), servicing: { enabled: true } }, [invoice()]);
    const first = mount();
    expect(((await screen.findByTestId('pay-invoice')) as HTMLButtonElement).disabled).toBe(false);
    expect(screen.queryByTestId('servicing-off-notice')).toBeNull();
    first.unmount();
    load(overview({ state: 'active' }), [invoice()]);
    mount();
    expect(((await screen.findByTestId('pay-invoice')) as HTMLButtonElement).disabled).toBe(false);
  });

  it('the 409 answer stays the backstop with a plain sentence', () => {
    expect(describePaymentError(new ApiError('x', 409, 'SUBSCRIPTION_SERVICING_DISABLED'))).toMatch(/cannot be submitted right now/);
  });
});

describe('pay dialog', () => {
  const proof = () => new File(['%PDF-1.4'], 'proof.pdf', { type: 'application/pdf' });
  async function openDialog(inv = invoice()) {
    load(overview(), [inv]);
    mount();
    const opener = await screen.findByTestId('pay-invoice');
    opener.focus();
    await userEvent.click(opener);
    const dialog = await screen.findByTestId('pay-invoice-dialog');
    await screen.findByTestId('receiving-accounts');
    return { dialog, opener };
  }
  async function fillAll(dialog: HTMLElement, file: File = proof()) {
    await userEvent.click(within(dialog).getByRole('radio'));
    await userEvent.type(within(dialog).getByLabelText('Transaction reference'), 'TXN-998877');
    await userEvent.upload(within(dialog).getByTestId('proof-input'), file);
    await userEvent.click(within(dialog).getByTestId('consent'));
  }

  it('shows the plan name, version and amount in the consent, and the receiving account', async () => {
    const { dialog } = await openDialog();
    expect(within(dialog).getByTestId('pay-amount').textContent).toBe('Rs. 15,000.00');
    expect(within(dialog).getByTestId('pay-plan').textContent).toBe('Growth, version 3');
    expect(within(dialog).getByTestId('consent').closest('label')!.textContent).toMatch(/Rs\. 15,000\.00.*Growth, version 3/);
    expect(within(dialog).getByText('OrderPilot Ltd')).toBeTruthy();
    expect(within(dialog).queryByTestId('terms-changed-notice')).toBeNull();
  });

  it('moves focus into the dialog and returns it to the opener on close', async () => {
    const { dialog, opener } = await openDialog();
    await waitFor(() => expect(dialog.contains(document.activeElement)).toBe(true));
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByTestId('pay-invoice-dialog')).toBeNull());
    await waitFor(() => expect(document.activeElement).toBe(opener));
  });

  it('refuses to submit without account, reference, proof and consent, one clear message at a time', async () => {
    const { dialog } = await openDialog();
    // one account is preselected; the reference is missing first
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    expect((await within(dialog).findByTestId('pay-error')).textContent).toMatch(/transaction reference/i);
    await userEvent.type(within(dialog).getByLabelText('Transaction reference'), 'TXN-998877');
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    expect((await within(dialog).findByTestId('pay-error')).textContent).toMatch(/Attach the payment proof/);
    await userEvent.upload(within(dialog).getByTestId('proof-input'), proof());
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    expect((await within(dialog).findByTestId('pay-error')).textContent).toMatch(/Confirm the plan and amount/);
    expect(api.submitPayment).not.toHaveBeenCalled();
  });

  it('mirrors the top-up proof rules: wrong type and over 10 MB are refused before any request', async () => {
    const { dialog } = await openDialog();
    await userEvent.type(within(dialog).getByLabelText('Transaction reference'), 'TXN-998877');
    await userEvent.click(within(dialog).getByTestId('consent'));
    fireEvent.change(within(dialog).getByTestId('proof-input'), { target: { files: [new File(['x'], 'a.gif', { type: 'image/gif' })] } });
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    expect((await within(dialog).findByTestId('pay-error')).textContent).toMatch(/JPG, PNG, WebP or PDF/);
    const big = new File(['x'], 'big.pdf', { type: 'application/pdf' });
    Object.defineProperty(big, 'size', { value: 11 * 1024 * 1024 });
    fireEvent.change(within(dialog).getByTestId('proof-input'), { target: { files: [big] } });
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    expect((await within(dialog).findByTestId('pay-error')).textContent).toMatch(/larger than 10 MB/);
    expect(api.submitPayment).not.toHaveBeenCalled();
  });

  it('submits the exact consent with an Idempotency-Key and then shows the pending confirmation (polite)', async () => {
    api.submitPayment.mockResolvedValue(payment());
    const { dialog } = await openDialog();
    await fillAll(dialog);
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    const done = await within(dialog).findByTestId('pay-invoice-done');
    expect(done.getAttribute('aria-live')).toBe('polite');
    expect(done.textContent).toMatch(/waiting to be verified/);
    expect(done.textContent).toMatch(/has not changed yet/);
    expect(api.submitPayment).toHaveBeenCalledTimes(1);
    const sent = api.submitPayment.mock.calls[0][0];
    expect(sent).toMatchObject({ invoiceId: 'i1', amountMinor: 1500000, receivingAccountId: 'acc1', reference: 'TXN-998877', acceptedPlanVersionId: 'v1', acceptedAmountMinor: 1500000, termsAcknowledged: false });
    expect(sent.idempotencyKey.length).toBeGreaterThan(8);
    expect(api.getInvoices.mock.calls.length).toBeGreaterThan(1);   // refreshed after submit
  });

  it('with changed terms, shows the notice and will not submit until the terms are accepted', async () => {
    api.submitPayment.mockResolvedValue(payment());
    const { dialog } = await openDialog(invoice({ terms_changed: true }));
    expect(within(dialog).getByTestId('terms-changed-notice')).toBeTruthy();
    await fillAll(dialog);
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    expect((await within(dialog).findByTestId('pay-error')).textContent).toMatch(/accept the changed plan terms/);
    expect(api.submitPayment).not.toHaveBeenCalled();
    await userEvent.click(within(dialog).getByTestId('terms-ack'));
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    await within(dialog).findByTestId('pay-invoice-done');
    expect(api.submitPayment.mock.calls[0][0].termsAcknowledged).toBe(true);
  });

  it.each([
    ['SUBSCRIPTION_PAYMENT_ALREADY_PENDING', 409, /already been submitted/],
    ['SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH', 422, /amount does not match/],
    ['SUBSCRIPTION_TERMS_CHANGED', 409, /terms on this invoice changed/],
    ['SUBSCRIPTION_SERVICING_DISABLED', 409, /cannot be submitted right now/],
    ['PAYMENT_REFERENCE_ALREADY_CLAIMED', 409, /already been used/],
  ])('shows a clear message for %s and never the raw code', async (code, status, message) => {
    api.submitPayment.mockRejectedValue(new ApiError('server words CODE', status, code));
    const { dialog } = await openDialog();
    await fillAll(dialog);
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    const text = (await within(dialog).findByTestId('pay-error')).textContent!;
    expect(text).toMatch(message);
    expect(text).not.toContain(code);
    expect(within(dialog).queryByTestId('pay-invoice-done')).toBeNull();
  });

  it('reuses the Idempotency-Key for a retry of the same claim and makes a new one when the claim changes', async () => {
    api.submitPayment.mockRejectedValueOnce(new ApiError('boom', 500, 'SERVER')).mockRejectedValueOnce(new ApiError('boom', 500, 'SERVER')).mockResolvedValue(payment());
    const { dialog } = await openDialog();
    await fillAll(dialog);
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    await within(dialog).findByTestId('pay-error');
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    await waitFor(() => expect(api.submitPayment).toHaveBeenCalledTimes(2));
    expect(api.submitPayment.mock.calls[1][0].idempotencyKey).toBe(api.submitPayment.mock.calls[0][0].idempotencyKey);
    await userEvent.type(within(dialog).getByLabelText('Transaction reference'), 'X');
    await userEvent.click(within(dialog).getByTestId('pay-submit'));
    await waitFor(() => expect(api.submitPayment).toHaveBeenCalledTimes(3));
    expect(api.submitPayment.mock.calls[2][0].idempotencyKey).not.toBe(api.submitPayment.mock.calls[0][0].idempotencyKey);
  });

  it('labels every control (account radios, reference, proof, consent)', async () => {
    const { dialog } = await openDialog();
    expect(within(dialog).getByRole('radio')).toBeTruthy();
    expect(within(dialog).getByLabelText('Transaction reference')).toBeTruthy();
    expect(within(dialog).getByLabelText('Payment proof')).toBeTruthy();
    expect(within(dialog).getByRole('checkbox', { name: /I confirm I paid/ })).toBeTruthy();
    expect(within(dialog).getByRole('group', { name: /Which account did you pay/ })).toBeTruthy();
  });
});

describe('describePaymentError', () => {
  it('falls back to a plain sentence', () => {
    expect(describePaymentError(new ApiError('x', 500))).toMatch(/server problem/);
    expect(describePaymentError(new ApiError('x', 403))).toMatch(/Only the restaurant owner/);
    expect(describePaymentError(new Error('PAYMENT_FAILED: Something short'))).toBe('Something short');
  });
});

describe('gating: only monthly restaurants get the subscription page', () => {
  it('monthly -> subscription billing', async () => {
    open('owner', 'monthly');
    load(overview());
    mount(<BillingModeSwitch />);
    expect(await screen.findByTestId('monthly-billing')).toBeTruthy();
    expect(screen.queryByTestId('payg-wallet-stub')).toBeNull();
  });

  it('PAYG (prepaid) renders the wallet exactly as before and never touches the subscription API', async () => {
    open('owner', 'prepaid');
    mount(<BillingModeSwitch />);
    expect(await screen.findByTestId('payg-wallet-stub')).toBeTruthy();
    expect(screen.queryByTestId('monthly-billing')).toBeNull();
    expect(screen.queryByTestId('weekly-billing-retired')).toBeNull();
    expect(api.getOverview).not.toHaveBeenCalled();
    expect(api.getInvoices).not.toHaveBeenCalled();
  });

  it('legacy (weekly) keeps its retirement message and never touches the subscription API', async () => {
    open('owner', 'weekly');
    mount(<BillingModeSwitch />);
    expect((await screen.findByTestId('weekly-billing-retired')).textContent).toMatch(/Weekly billing has been retired/);
    expect(screen.queryByTestId('monthly-billing')).toBeNull();
    expect(api.getOverview).not.toHaveBeenCalled();
  });
});

describe('invoice and receipt detail', () => {
  const paid = () => invoice({ id: 'i0', invoice_number: 'INV-0000', status: 'paid', paid_at: '2026-11-25T07:00:00+00:00', payment: { id: 'pay0', status: 'verified' }, has_receipt: true });
  const verified = () => payment({ id: 'pay0', invoice_id: 'i0', invoice_number: 'INV-0000', status: 'verified', verified_at: '2026-11-25T07:00:00+00:00', external_reference: 'REFPAID99', activated_period: { starts_at: '2026-11-30T19:00:00+00:00', ends_at: '2026-12-31T19:00:00+00:00' } });

  it('opens a branded invoice from the row, downloads and prints the server PDF, and switches to a separate receipt', async () => {
    load(overview(), [paid()], [verified()]);
    api.downloadInvoicePdf.mockResolvedValue(new Blob(['inv']));
    api.downloadReceipt.mockResolvedValue(new Blob(['rec']));
    mount();
    await userEvent.click(await screen.findByTestId('view-invoice-INV-0000'));
    const dialog = await screen.findByTestId('invoice-detail-dialog');
    expect(within(dialog).getByText('OrderPilot')).toBeTruthy();
    expect(within(dialog).getByTestId('invoice-detail-title').textContent).toBe('Invoice INV-0000');
    expect(within(dialog).getByText(/Billed to Hub/)).toBeTruthy();
    expect(within(dialog).getByTestId('invoice-detail-amount').textContent).toContain('15,000');
    expect(within(dialog).getByTestId('invoice-detail-status').textContent).toBe('Paid');
    expect(within(dialog).getByTestId('invoice-detail-payment').textContent).toContain('REFPAID99');

    await userEvent.click(within(dialog).getByTestId('invoice-detail-download'));
    await waitFor(() => expect(saveBlob).toHaveBeenCalledWith(expect.any(Blob), 'invoice-INV-0000.pdf'));
    await userEvent.click(within(dialog).getByTestId('invoice-detail-print'));
    await waitFor(() => expect(printBlob).toHaveBeenCalledTimes(1));
    expect(api.downloadInvoicePdf).toHaveBeenCalledTimes(2);

    await userEvent.click(within(dialog).getByTestId('invoice-detail-tab-receipt'));
    expect(within(dialog).getByTestId('invoice-detail-title').textContent).toBe('Payment receipt INV-0000');
    expect(within(dialog).getByTestId('receipt-reference').textContent).toBe('REFPAID99');
    await userEvent.click(within(dialog).getByTestId('invoice-detail-download'));
    await waitFor(() => expect(saveBlob).toHaveBeenCalledWith(expect.any(Blob), 'receipt-INV-0000.pdf'));
    expect(api.downloadReceipt).toHaveBeenCalledWith('pay0');
  });

  it('offers no receipt for an unpaid invoice and shows an error when the document cannot be loaded', async () => {
    load(overview(), [invoice()], []);
    api.downloadInvoicePdf.mockRejectedValue(new Error('x'));
    mount();
    await userEvent.click(await screen.findByTestId('view-invoice-INV-0001'));
    const dialog = await screen.findByTestId('invoice-detail-dialog');
    expect(within(dialog).queryByTestId('invoice-detail-tab-receipt')).toBeNull();
    await userEvent.click(within(dialog).getByTestId('invoice-detail-print'));
    expect((await within(dialog).findByTestId('invoice-detail-error')).textContent).toMatch(/could not be loaded/);
  });
});

describe('consolidated billing page', () => {
  it('shows one payment status and one Change plan entry for a submitted payment', async () => {
    load(overview(), [invoice({ payment: { id: 'pay1', status: 'pending_verification' } })], [payment()]);
    mount();
    expect(await screen.findAllByText(/waiting to be verified/)).toHaveLength(1);
    expect(screen.queryByTestId('payment-state')).toBeNull();
    expect(screen.queryByTestId('compare-plans')).toBeNull();
    expect(screen.getAllByRole('button', { name: /change plan/i })).toHaveLength(1);
    expect(screen.queryByText(/wallet|top-up|commission/i)).toBeNull();
  });
});

describe('owner billing-model transition', () => {
  const paygTerms = { commission_percent: '5', max_fee_minor: 10000, minimum_topup_minor: 50000, currency: 'PKR', terms_version: 'tv1' };
  const ready = { current_model: 'monthly_subscription', to_model: 'payg' as const, payg_terms_version: 'tv1', payg_terms: paygTerms, enabled: true, effective_at: '2026-12-31T19:00:00+00:00', readiness: { eligible: true, blockers: [], advisories: [] }, pending: null };

  it('is hidden while the server says transitions are unavailable and for a manager', async () => {
    load(overview());
    mount();
    await screen.findByTestId('monthly-billing');
    expect(screen.queryByTestId('model-transition-card')).toBeNull();
    cleanup();
    open('manager');
    api.getModelTransition.mockResolvedValue(ready);
    load(overview());
    mount();
    await screen.findByTestId('monthly-billing');
    expect(screen.queryByTestId('model-transition-card')).toBeNull();
  });

  it('needs consent to the PAYG terms shown, then asks Laravel to schedule it and says nothing changes before the paid period ends', async () => {
    load(overview());
    api.getModelTransition.mockResolvedValue(ready);
    api.requestModelTransition.mockResolvedValue({ id: 't1', status: 'scheduled', to_model: 'payg', effective_at: ready.effective_at, is_pending: true });
    mount();
    await userEvent.click(await screen.findByTestId('model-transition-open'));
    const confirm = await screen.findByTestId('model-transition-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    const terms = screen.getByTestId('model-transition-terms').textContent ?? '';
    expect(terms).toMatch(/5% commission on each eligible order \(up to Rs\. 100 per order\)/);
    expect(terms).toMatch(/minimum top-up Rs\. 500/);
    await userEvent.click(screen.getByTestId('model-transition-consent'));
    expect(confirm.disabled).toBe(false);
    api.getModelTransition.mockResolvedValue({ ...ready, pending: { id: 't1', status: 'scheduled', to_model: 'payg', effective_at: ready.effective_at, is_pending: true } });
    await userEvent.click(confirm);
    await waitFor(() => expect(api.requestModelTransition).toHaveBeenCalledTimes(1));
    expect(typeof api.requestModelTransition.mock.calls[0][0]).toBe('string');
    expect(api.requestModelTransition.mock.calls[0][1]).toBe('tv1');
    expect((await screen.findByTestId('model-transition-pending')).textContent).toMatch(/monthly plan works as usual/);
  });

  it('cannot confirm the switch to PAYG when the terms to accept are not available', async () => {
    load(overview());
    api.getModelTransition.mockResolvedValue({ ...ready, payg_terms: null });
    mount();
    expect((await screen.findByTestId('model-transition-open') as HTMLButtonElement).disabled).toBe(true);
  });

  it('lists blockers and disables the request when readiness fails; a pending request can be withdrawn', async () => {
    load(overview());
    api.getModelTransition.mockResolvedValue({ ...ready, readiness: { eligible: false, blockers: [{ code: 'OPEN_SUBSCRIPTION_INVOICE', message: 'An invoice is still open.' }], advisories: [] } });
    mount();
    expect((await screen.findByTestId('model-transition-blockers')).textContent).toContain('An invoice is still open.');
    expect((screen.getByTestId('model-transition-open') as HTMLButtonElement).disabled).toBe(true);
    cleanup();
    load(overview());
    api.getModelTransition.mockResolvedValue({ ...ready, readiness: null, pending: { id: 't9', status: 'scheduled', to_model: 'payg', effective_at: ready.effective_at, is_pending: true } });
    api.withdrawModelTransition.mockResolvedValue({ id: 't9', status: 'cancelled', to_model: 'payg', effective_at: null, is_pending: false });
    mount();
    await userEvent.click(await screen.findByTestId('model-transition-withdraw'));
    await waitFor(() => expect(api.withdrawModelTransition).toHaveBeenCalledWith('t9'));
  });

  it('a blocked or failed request says it needs OrderPilot approval, and an arranged-by-OrderPilot change cannot be withdrawn by the owner', async () => {
    load(overview());
    api.getModelTransition.mockResolvedValue({ ...ready, readiness: null, pending: { id: 't8', status: 'blocked', to_model: 'payg', effective_at: ready.effective_at, is_pending: true } });
    api.withdrawModelTransition.mockRejectedValue(new ApiError('no', 403, 'COMMERCIAL_MODEL_TRANSITION_NOT_WITHDRAWABLE'));
    mount();
    expect((await screen.findByTestId('model-transition-pending')).textContent).toMatch(/needs OrderPilot approval/);
    await userEvent.click(screen.getByTestId('model-transition-withdraw'));
    expect((await screen.findByTestId('model-transition-withdraw-error')).textContent).toMatch(/only OrderPilot can withdraw it/);
  });

  it('does not offer withdrawing a change OrderPilot arranged (the server says it is not withdrawable)', async () => {
    load(overview());
    api.getModelTransition.mockResolvedValue({ ...ready, readiness: null, pending: { id: 't7', status: 'scheduled', to_model: 'payg', effective_at: ready.effective_at, is_pending: true, withdrawable: false } });
    mount();
    expect((await screen.findByTestId('model-transition-arranged')).textContent).toMatch(/only OrderPilot can withdraw it/);
    expect(screen.queryByTestId('model-transition-withdraw')).toBeNull();
  });

  it('shows a clear message and clears the key when the terms changed under the owner', async () => {
    load(overview());
    api.getModelTransition.mockResolvedValue(ready);
    api.requestModelTransition.mockRejectedValue(new ApiError('changed', 409, 'PAYG_TERMS_CHANGED'));
    mount();
    await userEvent.click(await screen.findByTestId('model-transition-open'));
    await userEvent.click(await screen.findByTestId('model-transition-consent'));
    await userEvent.click(screen.getByTestId('model-transition-confirm'));
    expect((await screen.findByTestId('model-transition-error')).textContent).toMatch(/price or terms changed/);
  });
});

describe('owner billing-model transition: pay-as-you-go to a monthly plan', () => {
  const growth: any = { slug: 'growth', name: 'Growth', description: 'For busy kitchens', plan_id: 'p1', plan_version_id: 'v1', is_current: false, price: { amount_minor: 1500000, currency: 'PKR', interval: 'month' }, features: [{ key: 'ai_bot', label: 'AI ordering assistant' }, { key: 'analytics', label: 'Analytics' }] };
  const lite: any = { slug: 'lite', name: 'Lite', description: null, plan_id: 'p2', plan_version_id: 'v2', is_current: false, price: { amount_minor: 500000, currency: 'PKR', interval: 'month' }, features: [{ key: 'web_ordering', label: 'Web ordering' }] };
  const paygState = { current_model: 'payg', to_model: 'monthly_subscription' as const, payg_terms_version: 'tv1', payg_terms: null, plans: [lite, growth], pricing_terms_version: 'mp-1', enabled: true, effective_at: null, readiness: { eligible: true, blockers: [], advisories: [] }, pending: null };

  beforeEach(() => { open('owner', 'prepaid'); });

  it('is offered to a PAYG owner on the billing page beside the wallet, with each plan, its price and its features from the server', async () => {
    api.getModelTransition.mockResolvedValue(paygState);
    mount(<BillingModeSwitch />);
    expect(await screen.findByTestId('payg-wallet-stub')).toBeTruthy();
    const card = await screen.findByTestId('model-transition-card');
    expect(within(card).getByRole('heading', { name: 'Move to a monthly plan' })).toBeTruthy();
    expect(within(screen.getByTestId('model-transition-plan-growth')).getByText('Rs. 15,000')).toBeTruthy();
    expect(within(screen.getByTestId('model-transition-plan-growth')).getByText('AI ordering assistant')).toBeTruthy();
    expect(within(screen.getByTestId('model-transition-plan-lite')).getByText('Rs. 5,000')).toBeTruthy();
  });

  it('is not shown to a PAYG manager, nor when the server offers no plan', async () => {
    open('manager', 'prepaid');
    api.getModelTransition.mockResolvedValue(paygState);
    mount(<BillingModeSwitch />);
    await screen.findByTestId('payg-wallet-stub');
    expect(screen.queryByTestId('model-transition-card')).toBeNull();
    cleanup();
    open('owner', 'prepaid');
    api.getModelTransition.mockResolvedValue({ ...paygState, enabled: false, plans: [] });
    mount(<BillingModeSwitch />);
    await screen.findByTestId('payg-wallet-stub');
    expect(screen.queryByTestId('model-transition-card')).toBeNull();
  });

  it('shows the exact plan and price in the consent, needs the tick, and sends that plan, its price and the terms version', async () => {
    api.getModelTransition.mockResolvedValue(paygState);
    api.requestMonthlyTransition.mockResolvedValue({ id: 't1', status: 'executed', to_model: 'monthly_subscription', effective_at: null, is_pending: false });
    mount(<BillingModeSwitch />);
    await userEvent.click(await screen.findByTestId('model-transition-choose-growth'));
    const terms = await screen.findByTestId('model-transition-terms');
    expect(terms.textContent).toMatch(/Growth.*Rs\. 15,000.*per month, starting now/);
    const confirm = screen.getByTestId('model-transition-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await userEvent.click(screen.getByTestId('model-transition-consent'));
    expect(screen.getByTestId('model-transition-dialog').textContent).toMatch(/I agree to move to Growth at Rs\. 15,000 per month/);
    await userEvent.click(confirm);
    await waitFor(() => expect(api.requestMonthlyTransition).toHaveBeenCalledTimes(1));
    const [idem, chosen, version] = api.requestMonthlyTransition.mock.calls[0];
    expect(typeof idem).toBe('string');
    expect(chosen.plan_version_id).toBe('v1');
    expect(chosen.price.amount_minor).toBe(1500000);
    expect(version).toBe('mp-1');
    expect(api.requestModelTransition).not.toHaveBeenCalled();
  });

  it('lists the readiness blockers, disables choosing a plan, and tells the owner OrderPilot can help', async () => {
    api.getModelTransition.mockResolvedValue({ ...paygState, readiness: { eligible: false, blockers: [{ code: 'OPEN_WALLET_HOLDS', message: 'The wallet still holds funds for orders in flight.' }], advisories: [] } });
    mount(<BillingModeSwitch />);
    expect((await screen.findByTestId('model-transition-blockers')).textContent).toMatch(/still holds funds.*OrderPilot support/s);
    expect((screen.getByTestId('model-transition-choose-growth') as HTMLButtonElement).disabled).toBe(true);
  });

  it('refreshes and asks again when the price changed, and refuses nothing silently', async () => {
    api.getModelTransition.mockResolvedValue(paygState);
    api.requestMonthlyTransition.mockRejectedValue(new ApiError('changed', 409, 'SUBSCRIPTION_TERMS_CHANGED'));
    mount(<BillingModeSwitch />);
    await userEvent.click(await screen.findByTestId('model-transition-choose-lite'));
    await userEvent.click(await screen.findByTestId('model-transition-consent'));
    await userEvent.click(screen.getByTestId('model-transition-confirm'));
    expect((await screen.findByTestId('model-transition-error')).textContent).toMatch(/price or terms changed/);
    await waitFor(() => expect(api.getModelTransition.mock.calls.length).toBeGreaterThan(1));
  });
});

describe('compact billing page: one truthful summary (QA-BILL-4, 13, 14)', () => {
  it('puts the invoice to pay and one Pay button with its amount in the summary card', async () => {
    load(overview({ flags: { invoice_open: true, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false } }), [invoice()]);
    mount();
    const card = await screen.findByTestId('subscription-status-card');
    expect(within(card).getByTestId('open-invoice-amount').textContent).toBe('Rs. 15,000.00');
    expect((await within(card).findByTestId('pay-invoice')).textContent).toBe('Pay Rs. 15,000.00');
    expect(screen.getAllByTestId('pay-invoice')).toHaveLength(1);
  });

  it('shows one deadline while overdue: the pay-by date, never "Paid until"', async () => {
    load(overview({ state: 'grace', grace_ends_at: '2026-12-24T19:00:00+00:00' }), [invoice()]);
    mount();
    expect((await screen.findByTestId('grace-ends')).textContent).toMatch(/^25 Dec 2026, 12:00 am/);
    expect(screen.queryByTestId('covered-until')).toBeNull();
    expect(screen.getByTestId('subscription-status-card').textContent).not.toMatch(/Paid until/);
  });

  it('never says "Paid until" for a period that was never paid (a carried-over trial)', async () => {
    load(overview({ paid_until: null }));
    mount();
    const card = await screen.findByTestId('subscription-status-card');
    expect(card.textContent).not.toMatch(/paid until/i);
    expect(card.textContent).toMatch(/Active until/);
    expect(card.textContent).toMatch(/active until 1 Jan 2027/);
  });

  it('says "Paid until" from paid_until when the server reports a paid period', async () => {
    load(overview({ paid_until: '2026-12-31T19:00:00+00:00' }));
    mount();
    expect((await screen.findByTestId('covered-until')).textContent).toMatch(/^1 Jan 2027, 12:00 am/);
    expect(screen.getByTestId('subscription-status-card').textContent).toMatch(/Paid until/);
  });

  it('does not call the features of a stopped plan "not in your plan"', async () => {
    useWorkspaceStore.setState((st: any) => ({ currentWorkspace: { ...st.currentWorkspace, features: { ai_bot: false, analytics: false }, entitlements: { ai_bot: false, analytics: false } } }));
    load(overview({ state: 'expired' }));
    mount();
    expect(await screen.findByTestId('plan-features-stopped')).toBeTruthy();
    expect(screen.getByTestId('plan-features-card').textContent).not.toMatch(/not in your plan/);
  });

  it('shows a wallet balance kept from pay-as-you-go, and nothing when there is none', async () => {
    load(overview());
    wallet.getOverview.mockResolvedValue({ wallet: { currency: 'PKR', balance_minor: 500000, reserved_minor: 0, available_minor: 500000 } } as any);
    mount();
    expect((await screen.findByTestId('kept-wallet-balance')).textContent).toMatch(/Rs\. 5,000\.00 from pay-as-you-go/);
    cleanup();
    wallet.getOverview.mockResolvedValue({ wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } } as any);
    mount();
    await screen.findByTestId('subscription-status-card');
    await waitFor(() => expect(wallet.getOverview).toHaveBeenCalledTimes(2));
    expect(screen.queryByTestId('kept-wallet-balance')).toBeNull();
  });

  it('keeps features, AI use, cancel, switch and e-mail language under one "Plan details and settings" section', async () => {
    load(overview());
    mount();
    const details = await screen.findByTestId('plan-details');
    expect(details.tagName).toBe('DETAILS');
    expect(details.textContent).toMatch(/Plan details and settings/);
  });
});

describe('PAYG to monthly consent states the first invoice (QA-BILL-13)', () => {
  const growth: any = { slug: 'growth', name: 'Growth', description: null, plan_id: 'p1', plan_version_id: 'v1', is_current: false, price: { amount_minor: 1500000, currency: 'PKR', interval: 'month' }, features: [] };
  const state = { current_model: 'payg', to_model: 'monthly_subscription' as const, payg_terms_version: 'tv1', payg_terms: null, plans: [growth], pricing_terms_version: 'mp-1', enabled: true, effective_at: null, readiness: { eligible: true, blockers: [], advisories: [] }, pending: null };
  beforeEach(() => { open('owner', 'prepaid'); });

  it.each([
    [{ due_at: '2026-12-21T07:00:00+00:00', due_now: true, grace_ends_at: '2026-12-24T07:00:00+00:00' }, /first invoice of Rs\. 15,000 is issued now\. Please pay it by 24 Dec 2026/],
    [{ due_at: '2026-12-30T19:00:00+00:00', due_now: false, grace_ends_at: null }, /free trial continues\. Your first invoice of Rs\. 15,000 is due on 31 Dec 2026/],
    [undefined, /invoice of Rs\. 15,000 for your first month/],
  ])('first_invoice %j', async (fi, text) => {
    api.getModelTransition.mockResolvedValue({ ...state, first_invoice: fi } as any);
    mount(<BillingModeSwitch />);
    await userEvent.click(await screen.findByTestId('model-transition-choose-growth'));
    const copy = (await screen.findByTestId('model-transition-first-invoice')).textContent ?? '';
    expect(copy).toMatch(text);
    expect(screen.getByTestId('model-transition-dialog').textContent).not.toMatch(/Nothing is charged/);
  });
});
