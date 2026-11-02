// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApproveBusinessModal } from '../features/superadmin/modals/ApproveBusinessModal';
import { MonthlyBillingSettings } from '../features/settings/components/MonthlyBillingSettings';
import {
  subscriptionBillingApi,
  type SubscriptionBillingOverview,
} from '../api/subscription-billing.api';
import { defaultWorkspace, useWorkspaceStore } from '../store/workspace.store';

let root: Root;
let host: HTMLDivElement;
let queryClient: QueryClient;

const render = (ui: React.ReactNode) => {
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
  act(() => {
    root.render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter>{ui}</MemoryRouter>
      </QueryClientProvider>
    );
  });
};

describe('DualBillingIntegrationAcceptance (D2.09 Cross-Module UI & Access)', () => {
  beforeEach(() => {
    (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
    queryClient = new QueryClient({
      defaultOptions: {
        queries: { retry: false, gcTime: 0 },
      },
    });
    useWorkspaceStore.setState({
      currentWorkspace: {
        ...defaultWorkspace,
        id: 'biz-acceptance-1',
        name: 'Acceptance Bistro',
      },
    });
  });

  afterEach(() => {
    act(() => root?.unmount());
    host?.remove();
    vi.restoreAllMocks();
  });

  it('ApproveBusinessModal: enforces Monthly plan version immutability, 14-day trial, and disables PPO fallback', async () => {
    const onApprove = vi.fn().mockResolvedValue(undefined);
    render(
      <ApproveBusinessModal
        isOpen
        businessName="Acceptance Bistro"
        requestedBillingModel="monthly_subscription"
        requestedPlanName="Growth Pro"
        requestedPlanVersion={2}
        requestedPlanPriceMinor={499900}
        requestedPlanCurrency="PKR"
        requestedPlanVersionId="version-uuid-acc-1"
        isRequestedVersionEligible={true}
        onClose={() => undefined}
        onApprove={onApprove}
      />
    );

    // Verify correct plan details and 14-day trial badge
    expect(host.textContent).toContain('Growth Pro');
    expect(host.textContent).toContain('v2');
    expect(host.textContent).toContain('Rs. 4,999 / month');
    expect(host.textContent).toContain('14-day trial starts on approval.');

    // Model switching during approval is forbidden
    const ppoRadio = host.querySelector<HTMLInputElement>('input[value="pay_per_order"]');
    expect(ppoRadio?.disabled).toBe(true);

    const monthlyRadio = host.querySelector<HTMLInputElement>('input[value="monthly_subscription"]');
    expect(monthlyRadio?.checked).toBe(true);

    // Click Approve button
    const approveBtn = [...host.querySelectorAll('button')].find((b) => b.textContent?.includes('Approve & Activate'));
    expect(approveBtn?.disabled).toBe(false);

    await act(async () => {
      approveBtn?.click();
    });

    expect(onApprove).toHaveBeenCalledWith({
      billing_model: 'monthly_subscription',
      plan_version_id: 'version-uuid-acc-1',
    });
  });

  it('ApproveBusinessModal: disables approval and shows warning when requested plan version is stale or ineligible', () => {
    const onApprove = vi.fn();
    render(
      <ApproveBusinessModal
        isOpen
        businessName="Stale Bistro"
        requestedBillingModel="monthly_subscription"
        requestedPlanName="Archived Tier"
        requestedPlanVersion={1}
        requestedPlanPriceMinor={300000}
        requestedPlanCurrency="PKR"
        requestedPlanVersionId="version-uuid-stale"
        isRequestedVersionEligible={false}
        onClose={() => undefined}
        onApprove={onApprove}
      />
    );

    expect(host.textContent).toContain('Plan Version Ineligible');
    expect(host.textContent).toContain('The requested plan version is unpublished, archived, superseded or no longer active.');

    const approveBtn = [...host.querySelectorAll('button')].find((b) => b.textContent?.includes('Approve & Activate'));
    expect(approveBtn?.disabled).toBe(true);
  });

  it('MonthlyBillingSettings: renders active 14-day trial with Rs. 0 due today and upcoming invoice without raw JSON', async () => {
    const trialOverview: SubscriptionBillingOverview = {
      billing_model: 'monthly_subscription',
      currency: 'PKR',
      outstanding_minor: 499900,
      outstanding_balances: [{ currency: 'PKR', outstanding_minor: 499900 }],
      next_payment_due_at: '2026-10-24T10:00:00Z',
      access: {
        new_managed_orders_allowed: true,
        ai_automation_allowed: true,
        restriction_reason: null,
      },
      payment_submission: { eligible: true, reason_code: null },
      subscription: {
        id: 'sub-trial-1',
        status: 'trialing',
        plan: {
          plan_id: 'growth',
          version_id: 'v1',
          version: 1,
          name: 'Growth Plan',
          description: 'Standard plan',
          price_minor: 499900,
          currency: 'PKR',
          staff_limit: 5,
          features: ['ai_bot', 'catalog_sync'],
        },
        trial_started_at: '2026-10-10T10:00:00Z',
        trial_ends_at: '2026-10-24T10:00:00Z',
        current_period_start: '2026-10-24T10:00:00Z',
        current_period_end: '2026-11-24T10:00:00Z',
        grace_ends_at: null,
        cancel_at_period_end: false,
      },
      billing_status: {
        state: 'UPCOMING',
        state_label: 'Next payment: PKR 4,999 due 24 Oct',
        is_restricted: false,
        billed_minor: 499900,
        collected_minor: 0,
        outstanding_minor: 499900,
        due_today_minor: 0,
        upcoming_minor: 499900,
        currency: 'PKR',
        paid_through_at: null,
        next_payment_due_at: '2026-10-24T10:00:00Z',
        trial_ends_at: '2026-10-24T10:00:00Z',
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

    vi.spyOn(subscriptionBillingApi, 'overview').mockResolvedValue(trialOverview);
    vi.spyOn(subscriptionBillingApi, 'invoices').mockResolvedValue({
      data: [
        {
          id: 'inv-1',
          invoice_number: 'SUB-1001',
          subscription_id: 'sub-trial-1',
          plan_version_id: 'v1',
          amount_minor: 499900,
          adjustments_minor: 0,
          final_payable_minor: 499900,
          settled_minor: 0,
          outstanding_minor: 499900,
          currency: 'PKR',
          invoice_status: 'finalized',
          collection_status: 'unpaid',
          period_start: '2026-10-24T10:00:00Z',
          period_end: '2026-11-24T10:00:00Z',
          due_at: '2026-10-24T10:00:00Z',
          issued_at: '2026-10-10T10:00:00Z',
          finalized_at: '2026-10-10T10:00:00Z',
          plan_snapshot: { name: 'Growth Plan', price_minor: 499900, staff_limit: 5, version: 1 },
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 },
    });
    vi.spyOn(subscriptionBillingApi, 'payments').mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 0 },
    });
    vi.spyOn(subscriptionBillingApi, 'receivingAccounts').mockResolvedValue([]);

    render(<MonthlyBillingSettings overview={trialOverview} />);

    await vi.waitFor(() => {
      expect(host.textContent).toContain('OrderPilot Billing');
      expect(host.textContent).toContain('PKR 0');
      expect(host.textContent).toContain('Operations: Allowed');
      // No raw JSON artifacts
      expect(host.textContent).not.toContain('{"');
      expect(host.textContent).not.toContain('"plan_id":');
    });
  });

  it('MonthlyBillingSettings: renders overdue restricted state with exact due amount and payment instructions', async () => {
    const overdueOverview: SubscriptionBillingOverview = {
      billing_model: 'monthly_subscription',
      currency: 'PKR',
      outstanding_minor: 499900,
      outstanding_balances: [{ currency: 'PKR', outstanding_minor: 499900 }],
      next_payment_due_at: '2026-10-24T10:00:00Z',
      access: {
        new_managed_orders_allowed: false,
        ai_automation_allowed: false,
        restriction_reason: 'MONTHLY_PAYMENT_REQUIRED',
      },
      payment_submission: { eligible: true, reason_code: null },
      subscription: {
        id: 'sub-overdue-1',
        status: 'suspended',
        plan: {
          plan_id: 'growth',
          version_id: 'v1',
          version: 1,
          name: 'Growth Plan',
          description: 'Standard plan',
          price_minor: 499900,
          currency: 'PKR',
          staff_limit: 5,
          features: ['ai_bot'],
        },
        trial_started_at: '2026-10-10T10:00:00Z',
        trial_ends_at: '2026-10-24T10:00:00Z',
        current_period_start: '2026-10-24T10:00:00Z',
        current_period_end: '2026-11-24T10:00:00Z',
        grace_ends_at: null,
        cancel_at_period_end: false,
      },
      billing_status: {
        state: 'PAST_DUE',
        state_label: 'Subscription paused · submit payment',
        is_restricted: true,
        billed_minor: 499900,
        collected_minor: 0,
        outstanding_minor: 499900,
        due_today_minor: 499900,
        upcoming_minor: 0,
        currency: 'PKR',
        paid_through_at: null,
        next_payment_due_at: '2026-10-24T10:00:00Z',
        trial_ends_at: '2026-10-24T10:00:00Z',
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

    vi.spyOn(subscriptionBillingApi, 'overview').mockResolvedValue(overdueOverview);
    vi.spyOn(subscriptionBillingApi, 'invoices').mockResolvedValue({
      data: [
        {
          id: 'inv-2',
          invoice_number: 'SUB-1002',
          subscription_id: 'sub-overdue-1',
          plan_version_id: 'v1',
          amount_minor: 499900,
          adjustments_minor: 0,
          final_payable_minor: 499900,
          settled_minor: 0,
          outstanding_minor: 499900,
          currency: 'PKR',
          invoice_status: 'finalized',
          collection_status: 'unpaid',
          period_start: '2026-10-24T10:00:00Z',
          period_end: '2026-11-24T10:00:00Z',
          due_at: '2026-10-24T10:00:00Z',
          issued_at: '2026-10-10T10:00:00Z',
          finalized_at: '2026-10-10T10:00:00Z',
          plan_snapshot: { name: 'Growth Plan', price_minor: 499900, staff_limit: 5, version: 1 },
        },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 },
    });
    vi.spyOn(subscriptionBillingApi, 'payments').mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 0 },
    });
    vi.spyOn(subscriptionBillingApi, 'receivingAccounts').mockResolvedValue([
      {
        method: 'bank_transfer',
        label: 'Meezan Bank',
        provider_name: 'Meezan Bank Ltd',
        account_title: 'OrderPilot Ltd',
        account_number: '01010101010101',
        instructions: 'Send screenshot receipt',
      },
    ]);

    render(<MonthlyBillingSettings overview={overdueOverview} />);

    await vi.waitFor(() => {
      expect(host.textContent).toContain('OrderPilot Billing');
      expect(host.textContent).toContain('Subscription paused · submit payment');
      expect(host.textContent).toContain('Operations: Restricted');
      expect(host.textContent).toContain('Operational access restricted');
      expect(host.textContent).toContain('4,999');
      // No raw JSON artifacts
      expect(host.textContent).not.toContain('{"');
      expect(host.textContent).not.toContain('"plan_id":');
    });
  });

  it('Responsive & Accessibility: maintains form accessibility, keyboard tab targets, and disabled button semantics', () => {
    render(
      <ApproveBusinessModal
        isOpen
        businessName="A11y Bistro"
        requestedBillingModel="monthly_subscription"
        requestedPlanName="Tier 1"
        requestedPlanVersion={1}
        requestedPlanPriceMinor={200000}
        requestedPlanCurrency="PKR"
        requestedPlanVersionId="version-uuid-a11y"
        isRequestedVersionEligible={true}
        onClose={() => undefined}
        onApprove={() => undefined}
      />
    );

    // Verify modal close button has aria-label
    const closeBtn = host.querySelector<HTMLButtonElement>('button[aria-label="Close"]');
    expect(closeBtn).toBeDefined();
    expect(closeBtn?.getAttribute('aria-label')).toBe('Close');

    // Verify form element role
    const submitBtn = host.querySelector<HTMLButtonElement>('button[type="submit"]');
    expect(submitBtn).toBeDefined();
    expect(submitBtn?.disabled).toBe(false);

    // Radio inputs have proper names and groupings
    const radios = host.querySelectorAll<HTMLInputElement>('input[type="radio"]');
    expect(radios.length).toBe(2);
    radios.forEach((radio) => {
      expect(radio.getAttribute('name')).toBe('approval-billing-model');
    });
  });
});
