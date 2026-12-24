// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { PayInvoiceDialog } from '../features/billing/subscription/PayInvoiceDialog';
import type { OwnerSubscription } from '../features/billing/subscription/subscriptionBillingApi';
import { monthlyChipView } from '../lib/monthlyShell';

const TZ = 'Asia/Karachi';
const sub = (partial: Partial<OwnerSubscription>): OwnerSubscription => ({
  id: 's1', state: 'active', started_at: null, trial_ends_at: '2026-11-15T00:00:00Z', covered_until: '2027-01-10T12:00:00Z', grace_ends_at: null,
  cancel_at_period_end: false, cancel_effective_at: null, plan: null, covering_period: null, scheduled_change: null,
  flags: { invoice_open: false, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false }, ...partial,
});

afterEach(cleanup);

describe('accessibility regressions (Phase 4)', () => {
  it('the chip accessible name always begins with its visible text (WCAG 2.5.3 label in name)', () => {
    const cases: Partial<OwnerSubscription>[] = [
      { state: 'trialing', trial_ends_at: '2026-12-20T10:00:00Z' }, {}, { state: 'grace', grace_ends_at: '2027-01-14T12:00:00Z' },
      { state: 'expired' }, { state: 'cancelled' }, { cancel_at_period_end: true, cancel_effective_at: '2027-01-10T12:00:00Z' },
    ];
    for (const c of cases) {
      const chip = monthlyChipView(sub(c), TZ)!;
      expect(chip.label.startsWith(chip.text)).toBe(true);
    }
  });

  it('the pay dialog never leaves focus behind it while the payment accounts are still loading', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <PayInvoiceDialog
          open onOpenChange={() => {}} accounts={[]} accountsLoading onSubmitted={() => {}} onCloseAutoFocus={() => {}}
          invoice={{ id: 'i', invoice_number: 'OPS-1', kind: 'renewal', status: 'open', amount_minor: 100000, currency: 'PKR', plan_version_id: 'v', plan_name: 'Growth', plan_version: 1, expected_period_start: null, issued_at: null, due_at: null, paid_at: null, terms_changed: false, void_reason: null, payment: null, has_receipt: false }}
        />
      </QueryClientProvider>,
    );
    const dialog = await screen.findByTestId('pay-invoice-dialog');
    await waitFor(() => expect(dialog.contains(document.activeElement)).toBe(true));
  });
});
