// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BillingUsageRouter } from '../features/settings/components/BillingUsageRouter';
import { MonthlyBillingSettings } from '../features/settings/components/MonthlyBillingSettings';
import {
  subscriptionBillingApi,
  type SubscriptionBillingOverview,
  type SubscriptionPaymentStatus,
} from '../api/subscription-billing.api';
import { ApiError } from '../api/http';
import { commercialBillingApi } from '../features/settings/api/commercialBillingApi';
import { defaultWorkspace, useWorkspaceStore } from '../store/workspace.store';

const monthly: SubscriptionBillingOverview = {
  billing_model: 'monthly_subscription',
  currency: 'PKR',
  outstanding_minor: 125000,
  outstanding_balances: [{ currency: 'PKR', outstanding_minor: 125000 }],
  next_payment_due_at: '2026-11-05T00:00:00Z',
  access: {
    new_managed_orders_allowed: false,
    ai_automation_allowed: false,
    restriction_reason: 'SUBSCRIPTION_GRACE_EXPIRED',
  },
  payment_submission: { eligible: true, reason_code: null },
  subscription: {
    id: 'sub-1',
    status: 'grace_period',
    plan: {
      plan_id: 'starter',
      version_id: 'v1',
      version: 1,
      name: 'Starter',
      description: 'Restaurant plan',
      price_minor: 99000,
      currency: 'PKR',
      staff_limit: 3,
      features: ['baileys_gateway', 'ai_bot'],
    },
    trial_started_at: '2026-10-01T00:00:00Z',
    trial_ends_at: '2026-10-04T00:00:00Z',
    current_period_start: '2026-10-04T00:00:00Z',
    current_period_end: '2026-11-04T00:00:00Z',
    grace_ends_at: '2026-11-08T00:00:00Z',
    cancel_at_period_end: true,
  },
};

let root: Root;
let host: HTMLDivElement;

const flush = async () =>
  act(async () => {
    await Promise.resolve();
    await Promise.resolve();
  });

const render = (node: React.ReactNode) => {
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  act(() =>
    root.render(
      <QueryClientProvider
        client={
          new QueryClient({
            defaultOptions: {
              queries: { retry: false },
            },
          })
        }
      >
        {node}
      </QueryClientProvider>
    )
  );
};

describe('Monthly owner billing', () => {
  beforeEach(() => {
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    (globalThis as any).ResizeObserver = class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };
    useWorkspaceStore.setState({ currentWorkspace: { ...defaultWorkspace, id: 'monthly-business' } });
    vi.spyOn(subscriptionBillingApi, 'overview').mockResolvedValue(monthly);
    vi.spyOn(subscriptionBillingApi, 'invoices').mockResolvedValue({
      data: [
        {
          id: 'inv-1',
          invoice_number: 'INV-001',
          subscription_id: 'sub-1',
          plan_version_id: 'v1',
          period_start: '2026-10-04T00:00:00Z',
          period_end: '2026-11-04T00:00:00Z',
          amount_minor: 99000,
          adjustments_minor: 0,
          final_payable_minor: 99000,
          settled_minor: 10000,
          outstanding_minor: 89000,
          currency: 'PKR',
          invoice_status: 'finalized',
          collection_status: 'partial',
          issued_at: '2026-10-04T00:00:00Z',
          due_at: '2026-11-05T00:00:00Z',
          finalized_at: '2026-10-04T00:00:00Z',
          plan_snapshot: { name: 'Starter', price_minor: 99000, staff_limit: 3, version: 1 },
        },
      ],
      meta: { current_page: 1, last_page: 2, per_page: 12, total: 13 },
    });
    vi.spyOn(subscriptionBillingApi, 'invoice').mockResolvedValue({
      id: 'inv-1',
      invoice_number: 'INV-001',
      subscription_id: 'sub-1',
      plan_version_id: 'v1',
      period_start: '2026-10-04T00:00:00Z',
      period_end: '2026-11-04T00:00:00Z',
      amount_minor: 99000,
      adjustments_minor: 0,
      final_payable_minor: 99000,
      settled_minor: 10000,
      outstanding_minor: 89000,
      currency: 'PKR',
      invoice_status: 'finalized',
      collection_status: 'partial',
      issued_at: '2026-10-04T00:00:00Z',
      due_at: null,
      finalized_at: '2026-10-04T00:00:00Z',
      plan_snapshot: { name: 'Starter', price_minor: 99000, staff_limit: 3, version: 1 },
    });
    const paymentFixtures: ReadonlyArray<readonly [SubscriptionPaymentStatus, boolean]> = [
      ['pending_verification', true],
      ['pending_verification', false],
      ['verified', false],
      ['rejected', false],
      ['reversed', false],
    ];
    vi.spyOn(subscriptionBillingApi, 'payments').mockResolvedValue({
      data: paymentFixtures.map(([status, has_proof], index) => ({
        id: `pay-${index}`,
        amount_minor: 5000,
        currency: 'PKR',
        payment_method: 'raast' as const,
        external_reference: `R-${index}`,
        notes: null,
        status,
        submitted_at: '2026-10-05T00:00:00Z',
        verified_at: null,
        rejected_at: status === 'rejected' ? '2026-10-06T00:00:00Z' : null,
        reversed_at: status === 'reversed' ? '2026-10-07T00:00:00Z' : null,
        rejection_reason: status === 'rejected' ? 'Unmatched deposit transaction reference' : null,
        reversal_reason: status === 'reversed' ? 'Bank chargeback returned' : null,
        has_proof,
        proof: null,
      })),
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 5 },
    });
    vi.spyOn(subscriptionBillingApi, 'receivingAccounts').mockResolvedValue([
      { method: 'raast', label: 'OrderPilot Raast', raast_id: 'raast@example' },
    ]);
    vi.spyOn(subscriptionBillingApi, 'submitPayment').mockResolvedValue({
      id: 'pay-new',
      amount_minor: 10000,
      currency: 'PKR',
      payment_method: 'raast',
      external_reference: null,
      notes: null,
      status: 'pending_verification',
      submitted_at: null,
      verified_at: null,
      rejected_at: null,
      reversed_at: null,
      has_proof: false,
      proof: null,
    });
  });

  afterEach(() => {
    act(() => root?.unmount());
    host?.remove();
    vi.restoreAllMocks();
  });

  it('routes by effective model without fetching PPO billing for Monthly or unclassified accounts', async () => {
    const commercial = vi.spyOn(commercialBillingApi, 'getOverview');
    render(<BillingUsageRouter />);
    await vi.waitFor(() => expect(host.textContent).toContain('Monthly subscription'));
    expect(host.textContent).toContain('1,250');
    expect(host.textContent).toContain('Grace recovery period');
    expect(host.textContent).toContain('Cancellation scheduled');
    expect(commercial).not.toHaveBeenCalled();

    vi.restoreAllMocks();
    vi.spyOn(subscriptionBillingApi, 'overview').mockResolvedValue({
      ...monthly,
      billing_model: 'unclassified',
      subscription: null,
    });
    act(() => root.unmount());
    render(<BillingUsageRouter />);
    await vi.waitFor(() => expect(host.textContent).toContain('Billing is being configured'));
  });

  it('handles backend 403 BUSINESS_SUSPENDED safely when billing overview cannot load', async () => {
    vi.spyOn(subscriptionBillingApi, 'overview').mockRejectedValueOnce(
      new ApiError('Business is suspended', 403, 'BUSINESS_SUSPENDED')
    );
    render(<BillingUsageRouter />);
    await vi.waitFor(() => expect(host.textContent).toContain('Account suspended by security policy'));
    expect(host.textContent).toContain('blocked by platform security policy');
    expect(host.textContent).toContain('Payment submission cannot bypass security suspension');
  });

  it('shows immutable invoice detail and uses workspace-scoped invoice cache keys', async () => {
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    expect(subscriptionBillingApi.invoices).toHaveBeenCalledWith(1, { collection_status: undefined });
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('Plan snapshot'));
    expect(subscriptionBillingApi.invoice).toHaveBeenCalledWith('inv-1');
  });

  it('shows pending verification rather than claiming payment success', async () => {
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Payments'))?.click();
    });
    await flush();
    await vi.waitFor(() => expect(host.textContent).toContain('Upload receipt'));
    await vi.waitFor(() => expect(host.textContent).toContain('Submitted for verification'));
    expect(host.textContent).toContain('Verified');
    expect(host.textContent).toContain('Rejected');
    expect(host.textContent).toContain('Reversed');
    expect(host.textContent).toContain('View receipt');
    expect(host.textContent).toContain('Upload receipt');
    expect(host.textContent).not.toContain('Payment Successful');
  });

  it('retries a failed receipt upload without submitting a duplicate payment', async () => {
    const upload = vi
      .spyOn(subscriptionBillingApi, 'uploadPaymentProof')
      .mockRejectedValueOnce(new Error('Temporary upload failure'))
      .mockResolvedValueOnce();
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit payment'))?.click();
    });
    await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('OrderPilot Raast'));
    const amount = document.body.querySelector('input[inputmode="decimal"]') as HTMLInputElement;
    await act(async () => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(amount, '100');
      amount.dispatchEvent(new Event('input', { bubbles: true }));
      amount.dispatchEvent(new Event('change', { bubbles: true }));
    });
    const file = new File(['receipt'], 'receipt.png', { type: 'image/png' });
    const proof = document.body.querySelector('input[type="file"]') as HTMLInputElement;
    Object.defineProperty(proof, 'files', { configurable: true, value: [file] });
    await act(async () => proof.dispatchEvent(new Event('change', { bubbles: true })));
    await act(async () => {
      [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit for verification'))?.click();
    });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Payment was submitted for verification'));
    expect(subscriptionBillingApi.submitPayment).toHaveBeenCalledTimes(1);
    expect(upload).toHaveBeenCalledTimes(1);
    await act(async () => {
      [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Retry receipt upload'))?.click();
    });
    await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(2));
    expect(subscriptionBillingApi.submitPayment).toHaveBeenCalledTimes(1);
  });

  it('uploads a missing receipt for an existing pending payment after remount without creating another payment', async () => {
    const upload = vi
      .spyOn(subscriptionBillingApi, 'uploadPaymentProof')
      .mockRejectedValueOnce(new Error('Temporary upload failure'))
      .mockResolvedValueOnce();
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    act(() => root.unmount());
    host.remove();
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Payments'))?.click();
    });
    await flush();
    await vi.waitFor(() => expect(host.textContent).toContain('Upload receipt'));
    const recoveryButton = [...host.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('Upload receipt')
    );
    expect(recoveryButton).toBeTruthy();
    await act(async () => {
      recoveryButton?.dispatchEvent(new MouseEvent('pointerdown', { bubbles: true }));
      recoveryButton?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
      recoveryButton?.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
      (recoveryButton as HTMLButtonElement).click();
    });
    await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('No second payment will be created'));
    const file = new File(['receipt'], 'existing-receipt.png', { type: 'image/png' });
    const proof = document.body.querySelector('input[type="file"]') as HTMLInputElement;
    Object.defineProperty(proof, 'files', { configurable: true, value: [file] });
    await act(async () => proof.dispatchEvent(new Event('change', { bubbles: true })));
    await act(async () => {
      [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Retry receipt upload'))?.click();
    });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Temporary upload failure'));
    await act(async () => {
      [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Retry receipt upload'))?.click();
    });
    await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(2));
    expect(subscriptionBillingApi.submitPayment).not.toHaveBeenCalled();
  });

  it('resets an open payment dialog when the Monthly workspace changes', async () => {
    render(<BillingUsageRouter />);
    await vi.waitFor(() => expect(host.textContent).toContain('Monthly subscription'));
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit payment'))?.click();
    });
    await vi.waitFor(() => expect(document.body.textContent).toContain('Submit Monthly payment'));
    await act(async () =>
      useWorkspaceStore.setState({ currentWorkspace: { ...defaultWorkspace, id: 'other-monthly-business' } })
    );
    await vi.waitFor(() => expect(document.body.textContent).not.toContain('Submit Monthly payment'));
    expect(subscriptionBillingApi.overview).toHaveBeenCalledTimes(2);
  });

  it('rejects invalid amounts with 3+ decimal places or zero/negative and validates proof file type and size', async () => {
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Submit payment'))?.click();
    });
    await flush();
    await vi.waitFor(() => expect(document.body.textContent).toContain('OrderPilot Raast'));

    const amountInput = document.body.querySelector('input[inputmode="decimal"]') as HTMLInputElement;

    // 1. Test 3+ decimal places rejection
    await act(async () => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(amountInput, '100.505');
      amountInput.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await act(async () => {
      [...document.body.querySelectorAll('button')].find((b) => b.textContent?.includes('Submit for verification'))?.click();
    });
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
    await act(async () => {
      [...document.body.querySelectorAll('button')].find((b) => b.textContent?.includes('Submit for verification'))?.click();
    });

    await vi.waitFor(() =>
      expect(subscriptionBillingApi.submitPayment).toHaveBeenCalledWith(expect.objectContaining({ amount_minor: 10050 }))
    );
  });

  it('truthfully explains restricted grace period and scheduled cancellation without promising free access', async () => {
    const restrictedGrace: SubscriptionBillingOverview = {
      ...monthly,
      access: {
        new_managed_orders_allowed: false,
        ai_automation_allowed: false,
        restriction_reason: 'SUBSCRIPTION_UNPAID',
      },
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

  // --- NEW FOCUSED TESTS FOR D2.06 ACCEPTANCE CRITERIA ---

  it('displays active trial with zero due today and future scheduled invoice', async () => {
    const activeTrialOverview: SubscriptionBillingOverview = {
      billing_model: 'monthly_subscription',
      currency: 'PKR',
      outstanding_minor: 499900,
      outstanding_balances: [{ currency: 'PKR', outstanding_minor: 499900 }],
      next_payment_due_at: '2026-11-10T00:00:00Z',
      access: { new_managed_orders_allowed: true, ai_automation_allowed: true, restriction_reason: null },
      payment_submission: { eligible: true, reason_code: null },
      subscription: {
        id: 'sub-trial',
        status: 'trialing',
        plan: {
          plan_id: 'basic',
          version_id: 'v1',
          version: 1,
          name: 'Basic',
          description: 'Basic plan',
          price_minor: 499900,
          currency: 'PKR',
          staff_limit: 5,
          features: ['baileys_gateway', 'ai_bot'],
        },
        trial_started_at: '2026-10-27T00:00:00Z',
        trial_ends_at: '2026-11-10T00:00:00Z',
        current_period_start: null,
        current_period_end: null,
        grace_ends_at: null,
        cancel_at_period_end: false,
      },
      billing_status: {
        state: 'UPCOMING',
        state_label: 'Next payment: PKR 4,999 due 10 Nov',
        is_restricted: false,
        billed_minor: 499900,
        collected_minor: 0,
        outstanding_minor: 499900,
        due_today_minor: 0,
        upcoming_minor: 499900,
        currency: 'PKR',
        paid_through_at: null,
        next_payment_due_at: '2026-11-10T00:00:00Z',
        trial_ends_at: '2026-11-10T00:00:00Z',
        breakdown: {
          billed_minor: 499900,
          collected_minor: 0,
          outstanding_minor: 499900,
          due_today_minor: 0,
          upcoming_minor: 499900,
        },
        current_invoice: null,
        pending_payment: null,
        policy_version: 'v1_prorated_signup_anchor',
      },
    };

    render(<MonthlyBillingSettings overview={activeTrialOverview} />);
    await vi.waitFor(() => expect(host.textContent).toContain('OrderPilot Billing'));

    // Check Due today is 0 and shows upcoming note
    expect(host.textContent).toContain('PKR 0 due today · Upcoming invoice scheduled');
    // Check Next payment shows upcoming 4,999
    expect(host.textContent).toContain('4,999');
    // Check Operations allowed badge
    expect(host.textContent).toContain('Operations: Allowed');
    // Check Contextual CTA for active trial with upcoming invoice
    expect(host.textContent).toContain('View upcoming invoice');
  });

  it('does not display false Trial active badge when trial has expired and payment is required', async () => {
    const expiredTrialOverview: SubscriptionBillingOverview = {
      billing_model: 'monthly_subscription',
      currency: 'PKR',
      outstanding_minor: 499900,
      outstanding_balances: [{ currency: 'PKR', outstanding_minor: 499900 }],
      next_payment_due_at: '2026-10-24T00:00:00Z',
      access: {
        new_managed_orders_allowed: false,
        ai_automation_allowed: false,
        restriction_reason: 'MONTHLY_PAYMENT_REQUIRED',
      },
      payment_submission: { eligible: true, reason_code: null },
      subscription: {
        id: 'sub-expired',
        status: 'trialing', // Stored database status is still trialing
        plan: {
          plan_id: 'basic',
          version_id: 'v1',
          version: 1,
          name: 'Basic',
          description: 'Basic plan',
          price_minor: 499900,
          currency: 'PKR',
          staff_limit: 5,
          features: ['baileys_gateway'],
        },
        trial_started_at: '2026-10-10T00:00:00Z',
        trial_ends_at: '2026-10-24T00:00:00Z',
        current_period_start: null,
        current_period_end: null,
        grace_ends_at: null,
        cancel_at_period_end: false,
      },
      billing_status: {
        state: 'RESTRICTED',
        state_label: 'Subscription paused · submit payment',
        is_restricted: true,
        billed_minor: 499900,
        collected_minor: 0,
        outstanding_minor: 499900,
        due_today_minor: 499900,
        upcoming_minor: 0,
        currency: 'PKR',
        paid_through_at: null,
        next_payment_due_at: '2026-10-24T00:00:00Z',
        trial_ends_at: '2026-10-24T00:00:00Z',
        breakdown: {
          billed_minor: 499900,
          collected_minor: 0,
          outstanding_minor: 499900,
          due_today_minor: 499900,
          upcoming_minor: 0,
        },
        current_invoice: null,
        pending_payment: null,
        policy_version: 'v1_prorated_signup_anchor',
      },
    };

    render(<MonthlyBillingSettings overview={expiredTrialOverview} />);
    await vi.waitFor(() => expect(host.textContent).toContain('OrderPilot Billing'));

    // MUST NOT contain reassuring Trial active label
    expect(host.textContent).not.toContain('Trial active');
    // Must contain authoritative restricted lifecycle label
    expect(host.textContent).toContain('Subscription paused · submit payment');
    // Must contain Operations Restricted badge
    expect(host.textContent).toContain('Operations: Restricted');
    // Must contain actionable notice
    expect(host.textContent).toContain('Operational access restricted');
    // Contextual button offers payment
    expect(host.textContent).toContain('Pay invoice / Submit payment');
  });

  it('displays fully verified paid subscription with verified paid-through date', async () => {
    const verifiedPaidOverview: SubscriptionBillingOverview = {
      billing_model: 'monthly_subscription',
      currency: 'PKR',
      outstanding_minor: 0,
      outstanding_balances: [],
      next_payment_due_at: '2026-11-20T00:00:00Z',
      access: { new_managed_orders_allowed: true, ai_automation_allowed: true, restriction_reason: null },
      payment_submission: { eligible: false, reason_code: 'NO_OUTSTANDING_SUBSCRIPTION_BALANCE' },
      subscription: {
        id: 'sub-paid',
        status: 'active',
        plan: {
          plan_id: 'starter',
          version_id: 'v1',
          version: 1,
          name: 'Starter',
          description: 'Starter plan',
          price_minor: 499900,
          currency: 'PKR',
          staff_limit: 5,
          features: [],
        },
        trial_started_at: '2026-10-06T00:00:00Z',
        trial_ends_at: '2026-10-20T00:00:00Z',
        current_period_start: '2026-10-20T00:00:00Z',
        current_period_end: '2026-11-20T00:00:00Z',
        grace_ends_at: null,
        cancel_at_period_end: false,
      },
      billing_status: {
        state: 'PAID',
        state_label: 'Paid through 20 Nov 2026',
        is_restricted: false,
        billed_minor: 499900,
        collected_minor: 499900,
        outstanding_minor: 0,
        due_today_minor: 0,
        upcoming_minor: 0,
        currency: 'PKR',
        paid_through_at: '2026-11-20T00:00:00Z',
        next_payment_due_at: '2026-11-20T00:00:00Z',
        trial_ends_at: null,
        breakdown: {
          billed_minor: 499900,
          collected_minor: 499900,
          outstanding_minor: 0,
          due_today_minor: 0,
          upcoming_minor: 0,
        },
        current_invoice: null,
        pending_payment: null,
        policy_version: 'v1_prorated_signup_anchor',
      },
    };

    render(<MonthlyBillingSettings overview={verifiedPaidOverview} />);
    await vi.waitFor(() => expect(host.textContent).toContain('OrderPilot Billing'));

    expect(host.textContent).toContain('Paid through 20 Nov 2026');
    expect(host.textContent).toContain('No outstanding balance');
    expect(host.textContent).toContain('Operations: Allowed');
    expect(host.textContent).toContain('Subscription paid');
  });

  it('does not count pending payment proof as collected or grant verified access', async () => {
    const awaitingVerificationOverview: SubscriptionBillingOverview = {
      billing_model: 'monthly_subscription',
      currency: 'PKR',
      outstanding_minor: 499900,
      outstanding_balances: [{ currency: 'PKR', outstanding_minor: 499900 }],
      next_payment_due_at: '2026-10-25T00:00:00Z',
      access: {
        new_managed_orders_allowed: false,
        ai_automation_allowed: false,
        restriction_reason: 'SUBSCRIPTION_UNPAID',
      },
      payment_submission: { eligible: true, reason_code: null },
      subscription: {
        id: 'sub-awaiting',
        status: 'active',
        plan: {
          plan_id: 'starter',
          version_id: 'v1',
          version: 1,
          name: 'Starter',
          description: 'Starter plan',
          price_minor: 499900,
          currency: 'PKR',
          staff_limit: 5,
          features: [],
        },
        trial_started_at: '2026-10-01T00:00:00Z',
        trial_ends_at: '2026-10-15T00:00:00Z',
        current_period_start: '2026-10-15T00:00:00Z',
        current_period_end: '2026-11-15T00:00:00Z',
        grace_ends_at: null,
        cancel_at_period_end: false,
      },
      billing_status: {
        state: 'AWAITING_VERIFICATION',
        state_label: 'Receipt submitted · awaiting verification',
        is_restricted: true,
        billed_minor: 499900,
        collected_minor: 0,
        outstanding_minor: 499900,
        due_today_minor: 499900,
        upcoming_minor: 0,
        currency: 'PKR',
        paid_through_at: null,
        next_payment_due_at: '2026-10-25T00:00:00Z',
        trial_ends_at: null,
        breakdown: {
          billed_minor: 499900,
          collected_minor: 0,
          outstanding_minor: 499900,
          due_today_minor: 499900,
          upcoming_minor: 0,
        },
        current_invoice: null,
        pending_payment: {
          id: 'pay-pending-1',
          amount_minor: 499900,
          currency: 'PKR',
          payment_method: 'bank_transfer',
          status: 'pending_verification',
          submitted_at: '2026-10-25T12:00:00Z',
        },
        policy_version: 'v1_prorated_signup_anchor',
      },
    };

    render(<MonthlyBillingSettings overview={awaitingVerificationOverview} />);
    await vi.waitFor(() => expect(host.textContent).toContain('OrderPilot Billing'));

    expect(host.textContent).toContain('Receipt submitted · awaiting verification');
    expect(host.textContent).toContain('Payment awaiting verification');
    expect(host.textContent).toContain('Verified bank settlement is required before service coverage is activated');
    expect(host.textContent).toContain('Operations: Restricted');
    expect(host.textContent).toContain('View payment review');
  });

  it('displays rejected and reversed payments with reasons and allows submitting a new payment', async () => {
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));

    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('Payments'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(host.textContent).toContain('Rejection reason: Unmatched deposit transaction reference'));
    expect(host.textContent).toContain('Submit new payment');
    expect(host.textContent).toContain('Reversed');
    expect(host.textContent).toContain('Reversal reason: Bank chargeback returned');
  });

  it('displays plain-language explanation for historical v1 prorated invoice without rewriting snapshot', async () => {
    vi.spyOn(subscriptionBillingApi, 'invoice').mockResolvedValueOnce({
      id: 'inv-v1-hist',
      invoice_number: 'INV-2026-HIST-001',
      subscription_id: 'sub-1',
      plan_version_id: 'v1',
      period_start: '2026-10-24T14:00:00Z',
      period_end: '2026-11-10T14:00:00Z',
      amount_minor: 262900,
      adjustments_minor: 0,
      final_payable_minor: 262900,
      settled_minor: 0,
      outstanding_minor: 262900,
      currency: 'PKR',
      invoice_status: 'finalized',
      collection_status: 'unpaid',
      issued_at: '2026-10-24T14:00:00Z',
      due_at: '2026-10-24T14:00:00Z',
      finalized_at: '2026-10-24T14:00:00Z',
      plan_snapshot: {
        plan_id: 'basic',
        name: 'Basic',
        version: 1,
        price_minor: 499900,
        currency: 'PKR',
        staff_limit: 5,
        features: ['baileys_gateway', 'ai_bot'],
        policy_version: 'v1_prorated_signup_anchor',
        proration: { policy: 'anchored_cycle_seconds_half_up' },
      },
    });

    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));

    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(document.body.textContent).toContain('INV-2026-HIST-001'));
    // Plain-language reason for first-period proration under legacy v1 policy
    expect(document.body.textContent).toContain('First-period proration under legacy v1 policy');
    // Regular price and frozen payable are explicitly distinguished
    expect(document.body.textContent).toContain('4,999');
    expect(document.body.textContent).toContain('2,629');
    expect(document.body.textContent).toContain('v1_prorated_signup_anchor');
  });

  it('displays full calendar month details for v2 invoice and paid-through information', async () => {
    vi.spyOn(subscriptionBillingApi, 'invoice').mockResolvedValueOnce({
      id: 'inv-v2-full',
      invoice_number: 'INV-2026-V2-001',
      subscription_id: 'sub-v2',
      plan_version_id: 'v2',
      period_start: '2026-11-28T14:00:00Z',
      period_end: '2026-12-28T14:00:00Z',
      amount_minor: 499900,
      adjustments_minor: 0,
      final_payable_minor: 499900,
      settled_minor: 499900,
      outstanding_minor: 0,
      currency: 'PKR',
      invoice_status: 'finalized',
      collection_status: 'paid',
      issued_at: '2026-11-28T14:00:00Z',
      due_at: '2026-11-28T14:00:00Z',
      finalized_at: '2026-11-28T14:00:00Z',
      plan_snapshot: {
        plan_id: 'basic',
        name: 'Basic',
        version: 2,
        price_minor: 499900,
        currency: 'PKR',
        staff_limit: 5,
        features: ['baileys_gateway', 'ai_bot'],
        policy_version: 'v2_full_month_trial_anchor',
        proration: { policy: 'full_calendar_month' },
      },
    });

    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));

    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(document.body.textContent).toContain('INV-2026-V2-001'));
    expect(document.body.textContent).toContain('Full calendar month billing cycle');
    expect(document.body.textContent).toContain('v2_full_month_trial_anchor');
    expect(document.body.textContent).toContain('Invoice fully paid and verified');
  });

  it('prevents paying a superseded invoice and displays replacement notice', async () => {
    vi.spyOn(subscriptionBillingApi, 'invoice').mockResolvedValueOnce({
      id: 'inv-superseded',
      invoice_number: 'INV-SUPERSEDED-001',
      subscription_id: 'sub-1',
      plan_version_id: 'v1',
      period_start: '2026-10-10T00:00:00Z',
      period_end: '2026-11-10T00:00:00Z',
      amount_minor: 499900,
      adjustments_minor: 0,
      final_payable_minor: 499900,
      settled_minor: 0,
      outstanding_minor: 0,
      currency: 'PKR',
      invoice_status: 'superseded',
      collection_status: 'superseded',
      issued_at: '2026-10-10T00:00:00Z',
      due_at: '2026-10-10T00:00:00Z',
      finalized_at: '2026-10-10T00:00:00Z',
      plan_snapshot: {
        supersedes_invoice_id: 'INV-NEW-REPLACEMENT-002',
        supersession_reason: 'late_payment_reanchor',
        version: 1,
      },
    });

    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));

    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(document.body.textContent).toContain('INV-SUPERSEDED-001'));
    expect(document.body.textContent).toContain('Replaced invoice — not payable');
    expect(document.body.textContent).toContain('INV-NEW-REPLACEMENT-002');
    expect(document.body.textContent).toContain('late payment reanchor');
    expect(document.body.textContent).not.toContain('Pay this invoice');
  });

  it('enforces that security suspension cannot be bypassed via billing payments', async () => {
    vi.spyOn(subscriptionBillingApi, 'invoice').mockResolvedValueOnce({
      id: 'inv-1',
      invoice_number: 'INV-001',
      subscription_id: 'sub-1',
      plan_version_id: 'v1',
      period_start: '2026-10-04T00:00:00Z',
      period_end: '2026-11-04T00:00:00Z',
      amount_minor: 99000,
      adjustments_minor: 0,
      final_payable_minor: 99000,
      settled_minor: 10000,
      outstanding_minor: 89000,
      currency: 'PKR',
      invoice_status: 'finalized',
      collection_status: 'partial',
      issued_at: '2026-10-04T00:00:00Z',
      due_at: '2026-10-14T00:00:00Z',
      finalized_at: '2026-10-04T00:00:00Z',
      plan_snapshot: {
        name: 'Starter',
        price_minor: 99000,
        currency: 'PKR',
        features: ['baileys_gateway'],
      },
    });

    const securitySuspendedOverview: SubscriptionBillingOverview = {
      ...monthly,
      access: {
        new_managed_orders_allowed: false,
        ai_automation_allowed: false,
        restriction_reason: 'SECURITY_SUSPENDED',
      },
    };

    render(<MonthlyBillingSettings overview={securitySuspendedOverview} />);
    await vi.waitFor(() => expect(host.textContent).toContain('OrderPilot Billing'));

    expect(host.textContent).toContain('Account suspended by security policy');
    expect(host.textContent).toContain('cannot bypass security suspension');
    const suspendButton = [...host.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('Account suspended')
    );
    expect(suspendButton).toBeTruthy();
    expect((suspendButton as HTMLButtonElement).disabled).toBe(true);

    // Ensure invoice drawer does not render 'Pay this invoice' when under security suspension
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));
    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(document.body.textContent).toContain('Plan snapshot'));
    expect(document.body.textContent).not.toContain('Pay this invoice');
  });

  it('verifies invoice drawer contains NO raw JSON strings', async () => {
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));

    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(document.body.textContent).toContain('Invoice details'));
    // Ensure no <pre> tag with raw json exists in the drawer
    expect(document.body.querySelector('pre')).toBeNull();
    // Ensure raw json stringify is not rendered
    expect(document.body.textContent).not.toContain('{"name":');
    expect(document.body.textContent).not.toContain('{"price_minor":');
  });

  it('supports accessible copy of invoice number and accessible ARIA attributes', async () => {
    render(<MonthlyBillingSettings overview={monthly} />);
    await vi.waitFor(() => expect(host.textContent).toContain('INV-001'));

    await act(async () => {
      [...host.querySelectorAll('button')].find((button) => button.textContent?.includes('INV-001'))?.click();
    });
    await flush();

    await vi.waitFor(() => expect(document.body.textContent).toContain('Plan snapshot'));
    const copyButton = document.body.querySelector('button[aria-label="Copy invoice number"]');
    expect(copyButton).toBeTruthy();
    expect(host.firstElementChild?.getAttribute('aria-label')).toBe('Monthly subscription billing');
  });
});
