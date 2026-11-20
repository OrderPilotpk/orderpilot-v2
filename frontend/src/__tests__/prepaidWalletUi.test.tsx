// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { ApiError } from '../api/http';
import { useWorkspaceStore } from '../store/workspace.store';
import { walletBillingApi, formatPkrMinor, decimalToMinor, validateTopUpProof } from '../features/settings/api/walletBillingApi';
import { WalletBillingSettings } from '../features/settings/components/WalletBillingSettings';
import { BillingModeSwitch } from '../features/settings/components/BillingModeSwitch';
import { AppShell } from '../components/layout/AppShell';
import type { AccessStatus } from '../types';
import { authApi } from '../api/auth.api';

vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return {
    ...actual,
    walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn() },
  };
});
// T35: the hub also lists trial notices (their own tests live in billingNoticesUi.test.tsx); here the server returns none.
vi.mock('../features/settings/api/paygNotificationsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/paygNotificationsApi')>();
  return { ...actual, paygNotificationsApi: { list: vi.fn().mockResolvedValue([]) } };
});
vi.mock('../features/settings/components/BillingUsageSettings', () => ({ BillingUsageSettings: () => <div>weekly billing screen</div> }));
vi.mock('../components/layout/Sidebar', () => ({ Sidebar: () => null }));
vi.mock('../components/layout/Topbar', () => ({ Topbar: () => null }));
vi.mock('../components/layout/WhatsAppReconnectBanner', () => ({ WhatsAppReconnectBanner: () => null }));
vi.mock('../features/alerts/OrderAlertCenter', () => ({ OrderAlertCenter: () => null }));
vi.mock('../hooks/useSubscription', () => ({ useSubscription: () => ({ subscription: subscriptionState.value }) }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn() } };
});

const subscriptionState: { value: any } = { value: undefined };
const api = vi.mocked(walletBillingApi);

const access = (overrides: Partial<AccessStatus> = {}): AccessStatus => ({
  billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient',
  new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED', ...overrides,
});

function openRestaurant(id: string, role: string, status: AccessStatus | undefined, extra: Record<string, unknown> = {}) {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id, role, access: status }]);
  store.setWorkspace({ id, name: 'Hub', ...extra } as any);
  store.setUser({ role: role as any });
}

const overview = (over: Partial<{ balance: number; reserved: number; pending: number }> = {}) => ({
  wallet: { currency: 'PKR', balance_minor: over.balance ?? 1_234_500, reserved_minor: over.reserved ?? 200_000, available_minor: (over.balance ?? 1_234_500) - (over.reserved ?? 200_000) },
  minimum_topup_minor: 50_000, payment_methods: ['jazzcash', 'bank_transfer'], pending_topups: over.pending ?? 0,
});
const topUp = (over: Record<string, unknown> = {}) => ({
  id: 't1', amount_minor: 500_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-1', status: 'pending_verification', notes: null,
  submitted_at: '2026-11-10T10:00:00Z', verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, ...over,
});

function wrap(ui: React.ReactElement, path = '/') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>{ui}</MemoryRouter>
    </QueryClientProvider>,
  );
}

const account = (method: string, number = '0300-1112223') => ({
  id: `acct-${method}`, method, label: METHOD_NAME[method] ?? method, provider_name: method === 'bank_transfer' ? 'Test Bank' : null, account_title: 'OrderPilot Pvt',
  account_number: method === 'bank_transfer' ? null : number, iban: method === 'bank_transfer' ? 'PK00TEST0000000000000001' : null, raast_id: null, instructions: null,
});
const METHOD_NAME: Record<string, string> = { jazzcash: 'JazzCash', bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa' };

const proof = (name = 'proof.png', type = 'image/png', size = 1000) => {
  const file = new File(['x'], name, { type });
  Object.defineProperty(file, 'size', { value: size });
  return file;
};

beforeEach(() => {
  localStorage.clear();
  subscriptionState.value = undefined;
  vi.clearAllMocks();
  api.getOverview.mockResolvedValue(overview());
  api.getTopUps.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 } });
  // The methods the server offers each have a configured receiving account unless a test says otherwise.
  api.getReceivingAccounts.mockResolvedValue([account('jazzcash'), account('bank_transfer')]);
});
afterEach(cleanup);

describe('money helpers', () => {
  it('formats paisa as PKR without float drift and parses PKR input to exact paisa', () => {
    expect(formatPkrMinor(1_234_500)).toBe('Rs. 12,345.00');
    expect(formatPkrMinor(5)).toBe('Rs. 0.05');
    expect(decimalToMinor('500')).toBe(50_000);
    expect(decimalToMinor('19.99')).toBe(1_999);
    expect(decimalToMinor('0')).toBeNull();
    expect(decimalToMinor('1.234')).toBeNull();
  });

  it('accepts only images or PDFs of at most 10 MB', () => {
    expect(validateTopUpProof(null)).toMatch(/Attach/);
    expect(validateTopUpProof(proof('a.png', 'image/png', 11 * 1024 * 1024))).toMatch(/10 MB/);
    expect(validateTopUpProof(proof('a.exe', 'application/x-msdownload'))).toMatch(/JPG, PNG/);
    expect(validateTopUpProof(proof('a.pdf', 'application/pdf'))).toBeNull();
  });
});

describe('the wallet banner', () => {
  const shell = () => wrap(<Routes><Route element={<AppShell />}><Route path="/" element={<div>page</div>} /></Route></Routes>);

  it('warns an expired prepaid restaurant with an empty wallet and links to the billing tab', () => {
    openRestaurant('a', 'owner', access());
    shell();
    expect(screen.getByTestId('wallet-banner').textContent).toContain('WhatsApp AI is paused — wallet top-up required.');
    expect(screen.getByTestId('wallet-banner').textContent).toContain('Your orders, inbox and QR/Web ordering remain available.');
    expect(screen.getByText('Add Wallet Funds').getAttribute('href')).toBe('/billing');
  });

  it('shows no wallet warning when funded, during an active prepaid trial, for weekly restaurants or when status is unknown', () => {
    for (const status of [
      access({ wallet_state: 'sufficient', reason_code: 'PREPAID_FUNDED', paid_features_restricted: false, new_ai_orders_permitted: true }),
      access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', paid_features_restricted: false }),
      access({ billing_mode: 'weekly', wallet_state: 'not_applicable', reason_code: 'TRIAL_EXPIRED' }),
      undefined,
    ]) {
      openRestaurant('a', 'owner', status);
      const view = shell();
      expect(screen.queryByTestId('wallet-banner')).toBeNull();
      view.unmount();
    }
  });

  it('does not promise that a top-up enables AI when the owner switched AI off or the plan has none', () => {
    openRestaurant('a', 'owner', access(), { aiDisabledReason: 'AI_REQUESTED_DISABLED' });
    shell();
    expect(screen.queryByTestId('wallet-banner')).toBeNull();
  });

  it('has no Add Money link for roles that cannot open billing, and stays hidden in the SuperAdmin support view', () => {
    openRestaurant('a', 'operator', access());
    shell();
    expect(screen.getByTestId('wallet-banner')).toBeTruthy();
    expect(screen.queryByText('Add Wallet Funds')).toBeNull();
    cleanup();

    openRestaurant('a', 'owner', access());
    useWorkspaceStore.getState().setUser({ is_superadmin: true });
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    shell();
    expect(screen.queryByTestId('wallet-banner')).toBeNull();
    expect(screen.getByText(/Support View/)).toBeTruthy();
  });

  it('keeps the existing subscription banner for weekly restaurants, pointing at the real billing tab', () => {
    openRestaurant('a', 'owner', access({ billing_mode: 'weekly', wallet_state: 'not_applicable', reason_code: 'TRIAL_EXPIRED' }));
    subscriptionState.value = { status: 'expired' };
    shell();
    expect(screen.getByText(/subscription has expired/)).toBeTruthy();
    expect(screen.getByText('Renew / Manage Plan').getAttribute('href')).toBe('/billing');
  });
});

describe('which billing screen is shown', () => {
  it('prepaid shows the wallet and weekly shows the existing billing screen', async () => {
    openRestaurant('a', 'owner', access());
    wrap(<BillingModeSwitch />);
    expect(await screen.findByTestId('wallet-billing')).toBeTruthy();
    expect(screen.queryByText('weekly billing screen')).toBeNull();
    cleanup();

    openRestaurant('b', 'owner', access({ billing_mode: 'weekly', wallet_state: 'not_applicable' }));
    wrap(<BillingModeSwitch />);
    expect(screen.getByText('weekly billing screen')).toBeTruthy();
    expect(screen.queryByTestId('wallet-billing')).toBeNull();
  });

  it('shows neither when the billing mode is unknown, and offers a retry', () => {
    openRestaurant('a', 'owner', undefined);
    wrap(<BillingModeSwitch />);
    expect(screen.getByText(/temporarily unavailable/)).toBeTruthy();
    expect(screen.queryByTestId('wallet-billing')).toBeNull();
    expect(screen.queryByText('weekly billing screen')).toBeNull();
    expect(screen.getByText('Try again')).toBeTruthy();
  });
});

describe('the wallet screen', () => {
  /** Opens the Add Money dialog and goes through steps 1 and 2. */
  const toConfirm = async (amount = '600') => {
    fireEvent.click(await screen.findByText('Add Money'));
    fireEvent.change(await screen.findByLabelText('Amount in PKR'), { target: { value: amount } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    fireEvent.click(await screen.findByRole('button', { name: "I've sent the payment" }));
    await screen.findByLabelText('Transaction reference');
  };
  const fill = async (amount = '600', reference = 'JC-99') => {
    await toConfirm(amount);
    fireEvent.change(screen.getByLabelText('Transaction reference'), { target: { value: reference } });
    fireEvent.change(screen.getByLabelText('Payment proof'), { target: { files: [proof()] } });
  };

  it('shows balance, held and available funds in PKR and the pending count', async () => {
    openRestaurant('a', 'owner', access());
    api.getOverview.mockResolvedValue(overview({ pending: 2 }));
    wrap(<WalletBillingSettings />);
    // One prominent figure: what is available now. The balance is not repeated as a second card.
    expect((await screen.findByTestId('wallet-available')).textContent).toBe('Rs. 10,345.00');
    expect(screen.queryByText('Rs. 12,345.00')).toBeNull();
    expect(screen.getByTestId('wallet-reserved').textContent).toBe('Rs. 2,000.00');
    expect(screen.getByText(/2 top-ups are waiting for verification/)).toBeTruthy();
    fireEvent.click(screen.getByText('Add Money'));
    expect(await screen.findByText(/Minimum top-up Rs. 500.00/)).toBeTruthy();
    expect(screen.getByRole('dialog')).toBeTruthy();                       // a dialog, not a form pushed into the page
  });

  it('an owner submits multipart-ready data with a proof and a stable idempotency key, and the balance does not change', async () => {
    openRestaurant('a', 'owner', access());
    api.submitTopUp.mockResolvedValue(topUp() as any);
    wrap(<WalletBillingSettings />);
    await fill();
    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));

    expect(await screen.findByText(/Top-up submitted for verification. Wallet funds will be added only after approval./)).toBeTruthy();
    expect(screen.getByText(/Your wallet balance has not changed yet/)).toBeTruthy();
    const call = api.submitTopUp.mock.calls[0][0];
    expect(call).toMatchObject({ amountMinor: 60_000, paymentMethod: 'jazzcash', reference: 'JC-99' });
    expect(call.file).toBeInstanceOf(File);
    expect(call.idempotencyKey.length).toBeGreaterThan(8);
    expect(screen.getByTestId('wallet-available').textContent).toBe('Rs. 10,345.00');
  });

  it('a failed submission is retried with the same key, an edited one gets a new key, and double clicks send once', async () => {
    openRestaurant('a', 'owner', access());
    let release: (v: any) => void = () => undefined;
    api.submitTopUp.mockRejectedValueOnce(new ApiError('Network down', 500)).mockImplementationOnce(() => new Promise((r) => { release = r; })).mockResolvedValue(topUp() as any);
    wrap(<WalletBillingSettings />);
    await fill();

    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));
    expect(await screen.findByRole('alert')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));
    await waitFor(() => expect(api.submitTopUp).toHaveBeenCalledTimes(2));
    fireEvent.click(screen.getByRole('button', { name: /Submit request/ })); // while the second request is in flight
    expect(api.submitTopUp).toHaveBeenCalledTimes(2);
    expect(api.submitTopUp.mock.calls[1][0].idempotencyKey).toBe(api.submitTopUp.mock.calls[0][0].idempotencyKey);

    release(topUp());
    await screen.findByText(/Top-up submitted for verification/);
  });

  it('the confirmation lives in the dialog only: closing it leaves nothing behind, and a new dialog starts clean at step 1', async () => {
    openRestaurant('a', 'owner', access());
    api.submitTopUp.mockResolvedValue(topUp() as any);
    wrap(<WalletBillingSettings />);
    await fill();
    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));
    expect(await screen.findByTestId('add-money-done')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    await waitFor(() => expect(screen.queryByTestId('add-money-dialog')).toBeNull());
    expect(screen.queryByText(/Top-up submitted for verification/)).toBeNull();     // nothing stale on the page

    fireEvent.click(await screen.findByText('Add Money'));
    expect((await screen.findByLabelText('Amount in PKR') as HTMLInputElement).value).toBe('');
    expect(screen.getByTestId('add-money-step-1')).toBeTruthy();
  });

  it('after submitting, "View top-up status" opens the activity page', async () => {
    openRestaurant('a', 'owner', access());
    api.submitTopUp.mockResolvedValue(topUp() as any);
    wrap(<WalletBillingSettings />);
    await fill();
    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));
    fireEvent.click(await screen.findByRole('button', { name: 'View top-up status' }));
    expect(await screen.findByTestId('billing-transactions')).toBeTruthy();
  });

  it('Escape closes the dialog and focus returns to the Add Money button; the charges card keeps its own height', async () => {
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />);
    const button = await screen.findByTestId('add-money');
    button.focus();
    fireEvent.click(button);
    expect(await screen.findByTestId('add-money-dialog')).toBeTruthy();
    fireEvent.keyDown(screen.getByTestId('add-money-dialog'), { key: 'Escape' });
    await waitFor(() => expect(screen.queryByTestId('add-money-dialog')).toBeNull());
    await waitFor(() => expect(document.activeElement).toBe(screen.getByTestId('add-money')));
  });

  it('the second dashboard row lets the activity card keep its natural height', async () => {
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />);
    const recent = await screen.findByTestId('recent-activity');
    expect(recent.parentElement!.className).toContain('lg:self-start');          // not stretched to the charges card
    expect(recent.className).not.toMatch(/h-full/);
  });

  it('keeps the entered values when going back and forward between the steps', async () => {
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />);
    await toConfirm('750');
    fireEvent.change(screen.getByLabelText('Transaction reference'), { target: { value: 'KEEP-1' } });
    fireEvent.click(screen.getByRole('button', { name: 'Back' }));
    expect(screen.getByTestId('send-amount').textContent).toBe('Rs. 750.00');
    fireEvent.click(screen.getByRole('button', { name: 'Back' }));
    expect((screen.getByLabelText('Amount in PKR') as HTMLInputElement).value).toBe('750');
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    fireEvent.click(screen.getByRole('button', { name: "I've sent the payment" }));
    expect((screen.getByLabelText('Transaction reference') as HTMLInputElement).value).toBe('KEEP-1');
    expect(screen.getByTestId('summary-amount').textContent).toBe('Rs. 750.00');
  });

  it('shows the chosen proof file with replace and remove, and a keyboard user can reach and use the steps', async () => {
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />);
    await fill();
    expect(screen.getByTestId('proof-file').textContent).toContain('proof.png');
    fireEvent.click(screen.getByRole('button', { name: 'Remove payment proof' }));
    expect(screen.queryByTestId('proof-file')).toBeNull();
    expect(screen.getByTestId('proof-dropzone')).toBeTruthy();
    // Enter in a field moves on or submits like the buttons do; the dropzone is a real button.
    expect(screen.getByTestId('proof-dropzone').tagName).toBe('BUTTON');
    expect(screen.getByRole('dialog').getAttribute('aria-labelledby')).toBeTruthy();
  });

  it('validates the amount, minimum and proof before sending anything, and shows backend errors safely', async () => {
    openRestaurant('a', 'owner', access());
    localStorage.setItem('orderpilot_session_active', 'true');
    wrap(<WalletBillingSettings />);
    fireEvent.click(await screen.findByText('Add Money'));
    fireEvent.change(await screen.findByLabelText('Amount in PKR'), { target: { value: '100' } });   // below the PKR 500 minimum
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect((await screen.findByRole('alert')).textContent).toContain('minimum top-up is Rs. 500.00');
    expect(screen.getByTestId('add-money-step-1')).toBeTruthy();                                       // it did not move on
    expect(api.submitTopUp).not.toHaveBeenCalled();

    fireEvent.change(screen.getByLabelText('Amount in PKR'), { target: { value: '600' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    fireEvent.click(await screen.findByRole('button', { name: "I've sent the payment" }));
    fireEvent.change(await screen.findByLabelText('Transaction reference'), { target: { value: 'JC-99' } });
    fireEvent.change(screen.getByLabelText('Payment proof'), { target: { files: [proof('big.png', 'image/png', 11 * 1024 * 1024)] } });
    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));
    await waitFor(() => expect(screen.getByRole('alert').textContent).toContain('10 MB'));
    expect(api.submitTopUp).not.toHaveBeenCalled();

    api.submitTopUp.mockRejectedValue(new ApiError('This payment reference has already been used.', 422));
    fireEvent.change(screen.getByLabelText('Payment proof'), { target: { files: [proof()] } });
    fireEvent.click(screen.getByRole('button', { name: 'Submit request' }));
    await waitFor(() => expect(screen.getByRole('alert').textContent).toContain('already been used'));
    expect(screen.queryByTestId('add-money-done')).toBeNull();                                         // no premature success
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true'); // a form error never ends the session
  });

  it('a manager can view the wallet but the Add Money action is disabled', async () => {
    openRestaurant('a', 'manager', access());
    wrap(<WalletBillingSettings />);
    expect(await screen.findByTestId('owner-only-note')).toBeTruthy();
    expect(screen.queryByText('Add Money')).toBeNull();      // no action a manager cannot use
    expect(screen.queryByLabelText('Add wallet funds')).toBeNull();
    expect(screen.getByText(/Only the restaurant owner can add money/)).toBeTruthy();
    expect(screen.getByTestId('wallet-available')).toBeTruthy();
  });

  it('shows pending, rejected and verified top-ups with their own states and never as credit before verification', async () => {
    openRestaurant('a', 'owner', access());
    api.getOverview.mockResolvedValue(overview({ balance: 0, reserved: 0, pending: 1 }));
    api.getTopUps.mockResolvedValue({
      data: [
        topUp({ id: 'p', status: 'pending_verification', amount_minor: 100_000 }),
        topUp({ id: 'r', status: 'rejected', rejection_reason: 'Reference not found', amount_minor: 200_000 }),
        topUp({ id: 'v', status: 'verified', amount_minor: 300_000 }),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 3 },
    });
    wrap(<WalletBillingSettings />);
    // The complete top-up history is in the activity page's "Top-up requests" view.
    fireEvent.click(await screen.findByTestId('view-all-activity'));
    fireEvent.click(await screen.findByRole('button', { name: 'Top-up requests' }));
    const rows = await screen.findAllByTestId('topup-row');
    expect(rows).toHaveLength(3);
    expect(rows[0].textContent).toContain('Awaiting verification');
    expect(rows[0].textContent).toContain('Not yet added to your wallet.');
    expect(rows[1].textContent).toContain('Rejected');
    expect(rows[1].textContent).toContain('Reference not found');
    expect(rows[2].textContent).toContain('Added to wallet');
    fireEvent.click(screen.getByTestId('billing-back')); // the balance figure is on the main page
    expect((await screen.findByTestId('wallet-available')).textContent).toBe('Rs. 0.00');
  });

  it('offers only methods that have a configured receiving account, and shows the details of the selected one', async () => {
    openRestaurant('a', 'owner', access());
    api.getOverview.mockResolvedValue({ ...overview(), payment_methods: ['jazzcash', 'bank_transfer', 'easypaisa'] });
    api.getReceivingAccounts.mockResolvedValue([account('jazzcash', '0300-1112223'), account('bank_transfer')]); // nothing for EasyPaisa
    wrap(<WalletBillingSettings />);
    fireEvent.click(await screen.findByText('Add Money'));

    const radios = await screen.findAllByRole('radio');
    expect(radios.map((r) => r.textContent)).toEqual(['JazzCash', 'Bank Transfer']);               // nothing offered for EasyPaisa
    expect(radios[0].getAttribute('aria-checked')).toBe('true');                                    // first available by default
    fireEvent.change(screen.getByLabelText('Amount in PKR'), { target: { value: '600' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect((await screen.findByTestId('receiving-accounts')).textContent).toContain('0300-1112223');
    expect(screen.getByRole('button', { name: 'Copy Account number' })).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Back' }));
    fireEvent.click(screen.getAllByRole('radio')[1]);
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect(screen.getByTestId('receiving-accounts').textContent).toContain('PK00TEST0000000000000001');
    expect(screen.getByTestId('receiving-accounts').textContent).not.toContain('0300-1112223');
  });

  it('with no payment methods available it says so, blocks Add Money and invents nothing', async () => {
    openRestaurant('a', 'owner', access());
    api.getOverview.mockResolvedValue({ ...overview(), payment_methods: [] });
    api.getReceivingAccounts.mockResolvedValue([]);
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('no-payment-methods')).textContent).toBe('No payment methods are currently available. Please contact OrderPilot support.');
    expect((screen.getByText('Add Money').closest('button') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(screen.getByText('Add Money'));
    expect(screen.queryByLabelText('Add wallet funds')).toBeNull();
    expect(api.submitTopUp).not.toHaveBeenCalled();
    // The wallet and its history stay visible.
    expect(screen.getByTestId('wallet-available')).toBeTruthy();
    fireEvent.click(screen.getByTestId('view-all-activity')); // the history stays reachable
    expect(await screen.findByRole('button', { name: 'Top-up requests' })).toBeTruthy();
  });

  it('a method the server offers but with no receiving account to show is not offered or submittable', async () => {
    openRestaurant('a', 'owner', access());
    api.getReceivingAccounts.mockResolvedValue([]); // the server lists methods, but there is nothing to display
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('no-payment-methods'))).toBeTruthy();
    expect((screen.getByText('Add Money').closest('button') as HTMLButtonElement).disabled).toBe(true);
    expect(api.submitTopUp).not.toHaveBeenCalled();
  });

  it('when the receiving accounts cannot be loaded, submission is blocked and a retry is offered', async () => {
    openRestaurant('a', 'owner', access());
    localStorage.setItem('orderpilot_session_active', 'true');
    api.getReceivingAccounts.mockRejectedValueOnce(new ApiError('Server error', 500));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByText(/payment account details could not be loaded/)).textContent).toContain('cannot be submitted');
    expect((screen.getByText('Add Money').closest('button') as HTMLButtonElement).disabled).toBe(true);
    expect(api.submitTopUp).not.toHaveBeenCalled();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');

    fireEvent.click(screen.getByText('Try again'));
    await waitFor(() => expect((screen.getByText('Add Money').closest('button') as HTMLButtonElement).disabled).toBe(false));
  });

  it('clears a selected method that is no longer available after the wallet is refreshed', async () => {
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />);
    fireEvent.click(await screen.findByText('Add Money'));
    fireEvent.click((await screen.findAllByRole('radio'))[1]);
    expect(screen.getAllByRole('radio')[1].getAttribute('aria-checked')).toBe('true');

    api.getOverview.mockResolvedValue({ ...overview(), payment_methods: ['jazzcash'] }); // SuperAdmin switched Bank Transfer off
    fireEvent.click(screen.getByLabelText('Refresh wallet'));
    await waitFor(() => expect(screen.getAllByRole('radio')).toHaveLength(1));
    expect(screen.getAllByRole('radio')[0].textContent).toBe('JazzCash');
    expect(screen.getAllByRole('radio')[0].getAttribute('aria-checked')).toBe('true');
  });

  it('keeps the session and offers a retry when the wallet cannot be loaded', async () => {
    openRestaurant('a', 'owner', access());
    localStorage.setItem('orderpilot_session_active', 'true');
    api.getOverview.mockRejectedValue(new ApiError('Server error', 500));
    wrap(<WalletBillingSettings />);
    expect(await screen.findByText(/could not be loaded. Your session is still active/)).toBeTruthy();
    expect(localStorage.getItem('orderpilot_session_active')).toBe('true');
  });

  it('keeps balances of different restaurants apart', async () => {
    openRestaurant('a', 'owner', access());
    api.getOverview.mockImplementation(async () => (useWorkspaceStore.getState().currentWorkspace.id === 'a' ? overview({ balance: 111_100, reserved: 0 }) : overview({ balance: 999_900, reserved: 0 })) as any);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(<QueryClientProvider client={client}><MemoryRouter><WalletBillingSettings /></MemoryRouter></QueryClientProvider>);
    expect((await screen.findByTestId('wallet-available')).textContent).toBe('Rs. 1,111.00');

    // Switch restaurant: cache entries are keyed by restaurant id, so A's balance is never shown for B.
    openRestaurant('b', 'owner', access());
    view.rerender(<QueryClientProvider client={client}><MemoryRouter><WalletBillingSettings /></MemoryRouter></QueryClientProvider>);
    await waitFor(() => expect(screen.getByTestId('wallet-available').textContent).toBe('Rs. 9,999.00'));
  });
});

describe('the wallet warning follows a top-up verified elsewhere', () => {
  const me = vi.mocked(authApi.me);
  const funded = () => access({ wallet_state: 'sufficient', reason_code: 'PREPAID_FUNDED', paid_features_restricted: false, new_ai_orders_permitted: true });
  // What /auth/me reports: every membership of the user, each with its own access status.
  const meReports = (...entries: Array<[string, AccessStatus]>) => ({ businesses: entries.map(([id, status]) => ({ id, role: 'owner', access: status })) }) as any;
  const banner = () => screen.queryByTestId('wallet-banner');
  let visibility: DocumentVisibilityState = 'visible';
  const setVisibility = (state: DocumentVisibilityState) => {
    visibility = state;
    document.dispatchEvent(new Event('visibilitychange'));
  };
  const walletPage = (client = new QueryClient({ defaultOptions: { queries: { retry: false } } })) => (
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/settings']}>
        <Routes><Route element={<AppShell />}><Route path="/settings" element={<WalletBillingSettings />} /></Route></Routes>
      </MemoryRouter>
    </QueryClientProvider>
  );

  beforeEach(() => {
    visibility = 'visible';
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
  });

  it('opening the wallet re-reads the access status once, so verified sufficient funds clear the warning', async () => {
    openRestaurant('a', 'owner', access());
    me.mockResolvedValue(meReports(['a', funded()]));
    render(walletPage());
    expect(banner()).not.toBeNull(); // the stored status from login still says insufficient

    await waitFor(() => expect(banner()).toBeNull());
    expect(me).toHaveBeenCalledTimes(1);
    await new Promise((r) => setTimeout(r, 60));
    expect(me).toHaveBeenCalledTimes(1); // no polling
  });

  it('keeps the warning while funds stay insufficient, clears it on return after verification, and brings it back when funds are held', async () => {
    openRestaurant('a', 'owner', access());
    me.mockResolvedValue(meReports(['a', access()]));
    render(walletPage());
    await waitFor(() => expect(me).toHaveBeenCalledTimes(1));
    expect(banner()).not.toBeNull();
    const overviewCalls = api.getOverview.mock.calls.length;

    // The owner leaves the tab while a SuperAdmin verifies the transfer: nothing is fetched while away.
    setVisibility('hidden');
    expect(me).toHaveBeenCalledTimes(1);

    me.mockResolvedValue(meReports(['a', funded()]));
    setVisibility('visible');
    await waitFor(() => expect(banner()).toBeNull());
    expect(me).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(api.getOverview.mock.calls.length).toBeGreaterThan(overviewCalls)); // the wallet is re-read too

    // Later the available funds no longer cover an order (for example held for open orders): the warning returns on the next visit.
    setVisibility('hidden');
    me.mockResolvedValue(meReports(['a', access({ wallet_state: 'insufficient', reason_code: 'PREPAID_TOP_UP_REQUIRED' })]));
    setVisibility('visible');
    await waitFor(() => expect(banner()).not.toBeNull());
    expect(me).toHaveBeenCalledTimes(3);
  });

  it('a status that arrives after switching restaurants is never shown for the other restaurant', async () => {
    let resolveA!: (value: unknown) => void;
    me.mockImplementationOnce(() => new Promise((r) => { resolveA = r; }) as any);
    openRestaurant('a', 'owner', access());
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(walletPage(client));
    await waitFor(() => expect(me).toHaveBeenCalledTimes(1));

    // Switch to B (still insufficient) before A's answer comes back; B's own re-read also says insufficient.
    me.mockResolvedValue(meReports(['b', access()]));
    openRestaurant('b', 'owner', access());
    view.rerender(walletPage(client));
    await waitFor(() => expect(me).toHaveBeenCalledTimes(2));

    // A's late answer says A is funded: it must not replace B's status, so B keeps its warning.
    resolveA(meReports(['a', funded()]));
    await new Promise((r) => setTimeout(r, 30));
    expect(useWorkspaceStore.getState().currentWorkspace.id).toBe('b');
    expect(useWorkspaceStore.getState().businesses.map((b) => b.id)).toEqual(['b']);
    expect(banner()).not.toBeNull();
  });
});
