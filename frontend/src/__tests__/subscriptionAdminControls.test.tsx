// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from '../api/http';
import { planApi } from '../features/superadmin/finance/plans/planApi';
import { BusinessSubscriptionCard } from '../features/superadmin/finance/subscriptions/BusinessSubscriptionCard';
import { subscriptionApi } from '../features/superadmin/finance/subscriptions/subscriptionApi';
import { servicingStore } from '../features/superadmin/finance/subscriptions/servicingStore';
import { dayToIso, mapSubscriptionError, priceDeltaLabel } from '../features/superadmin/finance/subscriptions/subscriptionLogic';
import type { AdminActions, AdminSubscription, CommandResult, PlanChangePreview, SubscriptionAdminDetail } from '../features/superadmin/finance/subscriptions/subscriptionTypes';

// Minimal DOM matchers (the project does not ship jest-dom).
interface DomMatchers<R = unknown> {
  toHaveTextContent(expected: string | RegExp): R; toHaveAttribute(name: string, value?: unknown): R; toBeInTheDocument(): R;
  toBeDisabled(): R; toBeEnabled(): R; toBeChecked(): R; toHaveValue(value: string): R;
}
declare module 'vitest' { interface Assertion<T = any> extends DomMatchers<T> {} interface AsymmetricMatchersContaining extends DomMatchers {} }
expect.extend({
  toHaveTextContent(el: HTMLElement, expected: string | RegExp) {
    const text = (el.textContent ?? '').replace(/\s+/g, ' ');
    const pass = typeof expected === 'string' ? text.includes(expected) : expected.test(text);
    return { pass, message: () => `expected text "${text}" ${pass ? 'not ' : ''}to match ${String(expected)}` };
  },
  toHaveAttribute(el: HTMLElement, name: string, value?: unknown) {
    const actual = el.getAttribute(name);
    const pass = value === undefined ? actual !== null : typeof value === 'object' && value !== null && 'asymmetricMatch' in value ? (value as { asymmetricMatch(v: unknown): boolean }).asymmetricMatch(actual) : actual === value;
    return { pass, message: () => `expected attribute ${name}=${String(value)} but got ${String(actual)}` };
  },
  toBeInTheDocument(el: HTMLElement) { const pass = !!el && el.ownerDocument.contains(el); return { pass, message: () => 'expected element in document' }; },
  toBeDisabled(el: HTMLElement) { const pass = (el as HTMLButtonElement).disabled === true; return { pass, message: () => 'expected disabled' }; },
  toBeEnabled(el: HTMLElement) { const pass = (el as HTMLButtonElement).disabled === false; return { pass, message: () => 'expected enabled' }; },
  toBeChecked(el: HTMLElement) { const pass = (el as HTMLInputElement).checked === true; return { pass, message: () => 'expected checked' }; },
  toHaveValue(el: HTMLElement, value: string) { const actual = (el as HTMLInputElement).value; return { pass: actual === value, message: () => `expected value ${value} but got ${actual}` }; },
});

const click = async (el: Element) => { await act(async () => { fireEvent.click(el); }); };
const type = async (el: Element, value: string) => { await act(async () => { fireEvent.change(el, { target: { value } }); }); };
const wrap = (ui: React.ReactElement) => <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{ui}</QueryClientProvider>;

const v = (id: string, name: string, version: number, price: number) => ({ id, plan_id: `plan-${id}`, name, version, price_minor: price, currency: 'PKR' });
const growth = v('v-growth', 'Growth', 1, 500000);
const pro = v('v-pro', 'Pro', 2, 800000);

const NO_ACTIONS: AdminActions = { cancel_at_period_end: false, cancel_immediately: false, uncancel: false, complimentary: false, schedule_plan_change: false, cancel_plan_change: false };
const ALL_ACTIONS: AdminActions = { cancel_at_period_end: true, cancel_immediately: true, uncancel: false, complimentary: true, schedule_plan_change: true, cancel_plan_change: false };

const sub = (over: Partial<AdminSubscription> = {}): AdminSubscription => ({
  id: 'sub-1', lock_version: 4, is_current: true, state: 'active',
  status: { state: 'active', since: '2026-12-01T00:00:00Z', covered_until: '2027-01-01T00:00:00Z', grace_ends_at: null, cancel_at_period_end: false, cancel_effective_at: null },
  started_at: '2026-12-01T00:00:00Z', trial_ends_at: null, grace_allowed: true, timezone: 'Asia/Karachi', plan_version: growth,
  cancellation: { at_period_end: false, effective_at: null, reason: null, closed: false }, scheduled_change: null,
  coverage_timeline: [
    { id: 'p1', starts_at: '2026-11-01T00:00:00Z', ends_at: '2026-12-01T00:00:00Z', source: 'payment', reason: null, plan_version: growth, voided: true, voided_at: '2026-11-20T00:00:00Z', void_reason: 'Bank recalled' },
    { id: 'p2', starts_at: '2026-12-01T00:00:00Z', ends_at: '2027-01-01T00:00:00Z', source: 'complimentary', reason: 'Goodwill', plan_version: growth, voided: false, voided_at: null, void_reason: null },
  ],
  invoices_summary: { total: 0, open: 0, paid: 0, void: 0, open_amount_minor: 0, latest: null }, plan_version_history: [growth], transitions: [], ...over,
});
const detail = (over: Partial<SubscriptionAdminDetail> = {}): SubscriptionAdminDetail => ({
  business_id: 'biz-1', billing_model: 'monthly_subscription', servicing_enabled: true, transition_pending: false, can_assign: false, subscription: sub(), actions: ALL_ACTIONS, ...over,
});
const result = (d: SubscriptionAdminDetail): CommandResult => ({ result: {}, replayed: false, detail: d });
const preview = (over: Partial<PlanChangePreview> = {}): PlanChangePreview => ({
  from: growth, to: pro, price_delta_minor: 300000, direction: 'upgrade', notice_days: 30, earliest_effective_start: '2027-01-08T12:00:00.000Z', suggested_effective_start: '2027-02-01T00:00:00.000Z', ...over,
});
const planList = [
  { id: 'plan-growth', slug: 'g', internal_name: 'Growth plan', status: 'published', visibility: 'public', display_order: 1, is_recommended: false, current_version: { ...growth, description: null, interval: 'month', features: [], limits: {}, status: 'published' }, draft_version: null, subscribers: null, updated_at: '' },
  { id: 'plan-pro', slug: 'p', internal_name: 'Pro plan', status: 'published', visibility: 'private', display_order: 2, is_recommended: false, current_version: { ...pro, description: null, interval: 'month', features: [], limits: {}, status: 'published' }, draft_version: null, subscribers: null, updated_at: '' },
];

beforeEach(() => {
  (globalThis as { ResizeObserver?: unknown }).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  servicingStore.reset();
  vi.spyOn(subscriptionApi, 'invoices').mockResolvedValue({ data: [] } as never);
  vi.spyOn(subscriptionApi, 'grants').mockResolvedValue([]);
  vi.spyOn(planApi, 'catalog').mockResolvedValue({ currency: 'PKR', interval: 'month', features: [], limits: [] } as never);
  vi.spyOn(planApi, 'list').mockResolvedValue(planList as never);
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); servicingStore.reset(); });

async function renderCard(d: SubscriptionAdminDetail, prop: null | undefined = undefined) {
  vi.spyOn(subscriptionApi, 'detail').mockResolvedValue(d);
  render(wrap(<BusinessSubscriptionCard businessId="biz-1" subscription={prop} />));
  if (d.billing_model === 'monthly_subscription') await screen.findByTestId('business-subscription');
}

describe('visibility', () => {
  it('renders nothing for a PAYG or legacy restaurant', async () => {
    await renderCard(detail({ billing_model: 'payg', subscription: null, can_assign: false, actions: NO_ACTIONS }));
    await waitFor(() => expect(subscriptionApi.detail).toHaveBeenCalled());
    expect(screen.queryByTestId('business-subscription')).toBeNull();
  });

  it('shows the coverage timeline with complimentary and voided periods and no tax wording', async () => {
    await renderCard(detail());
    const rows = await screen.findAllByTestId('period-row');
    expect(rows).toHaveLength(2);
    expect(rows[0]).toHaveAttribute('data-voided', 'true');
    expect(rows[0]).toHaveTextContent('voided: Bank recalled');
    expect(rows[1]).toHaveAttribute('data-source', 'complimentary');
    expect(rows[1]).toHaveTextContent('Goodwill');
    expect(screen.getByTestId('business-subscription').textContent).not.toMatch(/\b(tax|vat|gst|ntn|fbr)\b/i);
  });

  it('shows the scheduled change with the price difference and the pending cancellation', async () => {
    await renderCard(detail({ subscription: sub({
      scheduled_change: { plan_version: pro, effective_period_start: '2027-02-01T00:00:00Z', notice_at: '2026-12-05T00:00:00Z', price_delta_minor: 300000 },
      cancellation: { at_period_end: true, effective_at: '2027-01-01T00:00:00Z', reason: 'Customer asked', closed: false },
    }), actions: { ...ALL_ACTIONS, uncancel: true, cancel_plan_change: true, schedule_plan_change: false, cancel_at_period_end: false } }));
    expect(await screen.findByTestId('scheduled-change')).toHaveTextContent('Growth v1 to Pro v2');
    expect(screen.getByTestId('scheduled-change')).toHaveTextContent('+Rs. 3,000');
    expect(screen.getByTestId('cancellation-pending')).toHaveTextContent('Customer asked');
    expect(screen.getByTestId('action-uncancel')).toBeEnabled();
    expect(screen.getByTestId('action-schedule')).toBeDisabled();
    expect(screen.getByTestId('action-unschedule')).toBeEnabled();
  });
});

describe('gates', () => {
  it('disables every action while a billing-model switch is pending and says why', async () => {
    await renderCard(detail({ transition_pending: true }));
    expect(await screen.findByTestId('transition-pending')).toBeInTheDocument();
    for (const id of ['action-cancel', 'action-complimentary', 'action-schedule']) expect(screen.getByTestId(id)).toBeDisabled();
  });

  it('disables every action when the server says servicing is off, and keeps reading', async () => {
    await renderCard(detail({ servicing_enabled: false }));
    expect(await screen.findByTestId('action-cancel')).toBeDisabled();
    expect(screen.getByTestId('action-cancel')).toHaveAttribute('title', expect.stringContaining('switched off'));
    expect(screen.getByTestId('coverage-timeline')).toBeInTheDocument();
  });

  it('switches the dialog off after a SUBSCRIPTION_SERVICING_DISABLED refusal and shows the banner', async () => {
    await renderCard(detail());
    vi.spyOn(subscriptionApi, 'uncancel').mockRejectedValue(new ApiError('x', 409, 'SUBSCRIPTION_SERVICING_DISABLED'));
    vi.spyOn(subscriptionApi, 'complimentary').mockRejectedValue(new ApiError('x', 409, 'SUBSCRIPTION_SERVICING_DISABLED'));
    await click(await screen.findByTestId('action-complimentary'));
    const dlg = await screen.findByTestId('complimentary-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Outage goodwill');
    await click(within(dlg).getByTestId('control-confirm'));
    await click(within(dlg).getByTestId('reason-confirm'));
    expect(await within(dlg).findByTestId('dialog-error')).toHaveAttribute('data-code', 'SUBSCRIPTION_SERVICING_DISABLED');
    expect(screen.getByTestId('servicing-disabled-banner')).toBeInTheDocument();
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();
  });
});

describe('assign', () => {
  it('needs a plan version and a reason, then posts once with an idempotency key and announces the result', async () => {
    const assign = vi.spyOn(subscriptionApi, 'assign').mockResolvedValue(result(detail()));
    await renderCard(detail({ subscription: null, can_assign: true, actions: NO_ACTIONS }));
    expect(await screen.findByTestId('no-subscription')).toBeInTheDocument();
    await click(screen.getByTestId('action-assign'));
    const dlg = await screen.findByTestId('assign-dialog');
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();
    await waitFor(() => expect(within(dlg).getAllByRole('option').length).toBe(3));
    await type(within(dlg).getByTestId('assign-version'), 'v-growth');
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();                   // reason still missing
    await type(within(dlg).getByTestId('reason-input'), 'Onboarded by phone');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(assign).toHaveBeenCalledTimes(1));
    expect(assign).toHaveBeenCalledWith('biz-1', { plan_version_id: 'v-growth', reason: 'Onboarded by phone' }, expect.stringMatching(/^ui-/));
    expect(await screen.findByTestId('subscription-live')).toHaveTextContent('Subscription assigned');
    expect(screen.getByTestId('subscription-live')).toHaveAttribute('aria-live', 'polite');
  });
});

describe('cancel and uncancel', () => {
  it('cancels at period end by default, with the reason, lock_version and no immediate confirmation', async () => {
    const cancel = vi.spyOn(subscriptionApi, 'cancelSubscription').mockResolvedValue(result(detail()));
    await renderCard(detail());
    await click(await screen.findByTestId('action-cancel'));
    const dlg = await screen.findByTestId('cancel-dialog');
    expect(within(dlg).getByTestId('cancel-mode-period-end')).toBeChecked();
    expect(within(dlg).queryByTestId('control-confirm')).toBeNull();
    await type(within(dlg).getByTestId('reason-input'), 'Customer asked to stop');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(cancel).toHaveBeenCalledTimes(1));
    expect(cancel).toHaveBeenCalledWith('biz-1', { mode: 'period_end', reason: 'Customer asked to stop', lock_version: 4, confirm_immediate: undefined }, expect.any(String));
    expect(await screen.findByTestId('subscription-live')).toHaveTextContent('No money was moved');
  });

  it('an immediate cancellation needs an explicit confirmation and is sent as confirmed', async () => {
    const cancel = vi.spyOn(subscriptionApi, 'cancelSubscription').mockResolvedValue(result(detail()));
    await renderCard(detail());
    await click(await screen.findByTestId('action-cancel'));
    const dlg = await screen.findByTestId('cancel-dialog');
    await click(within(dlg).getByTestId('cancel-mode-immediate'));
    await type(within(dlg).getByTestId('reason-input'), 'Fraud suspected');
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();
    await click(within(dlg).getByTestId('control-confirm'));
    expect(within(dlg).getByTestId('reason-confirm')).toBeEnabled();
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(cancel).toHaveBeenCalledTimes(1));
    expect(cancel.mock.calls[0][1]).toMatchObject({ mode: 'immediate', confirm_immediate: true });
  });

  it('uncancel is only offered while a cancellation is pending, explains the no-resurrection rule and sends lock_version', async () => {
    const uncancel = vi.spyOn(subscriptionApi, 'uncancel').mockResolvedValue(result(detail()));
    await renderCard(detail({ subscription: sub({ cancellation: { at_period_end: true, effective_at: '2027-01-01T00:00:00Z', reason: 'x', closed: false } }), actions: { ...ALL_ACTIONS, uncancel: true, cancel_at_period_end: false } }));
    await click(await screen.findByTestId('action-uncancel'));
    const dlg = await screen.findByTestId('uncancel-dialog');
    expect(dlg).toHaveTextContent('cannot be reopened');
    expect(dlg).toHaveTextContent('not restored');
    await type(within(dlg).getByTestId('reason-input'), 'Customer changed their mind');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(uncancel).toHaveBeenCalledWith('biz-1', { reason: 'Customer changed their mind', lock_version: 4 }, expect.any(String)));
  });

  it('a closed subscription offers no cancellation, withdrawal, free months or plan change', async () => {
    await renderCard(detail({ subscription: sub({ state: 'cancelled', cancellation: { at_period_end: false, effective_at: '2026-12-01T00:00:00Z', reason: 'x', closed: true } }), actions: NO_ACTIONS, can_assign: true }));
    await screen.findByTestId('subscription-actions');
    for (const id of ['action-cancel', 'action-uncancel', 'action-complimentary', 'action-schedule', 'action-unschedule']) expect(screen.getByTestId(id)).toBeDisabled();
    expect(screen.getByTestId('action-assign')).toBeEnabled();
  });

  it('shows a readable version-conflict error inside the dialog and keeps it open', async () => {
    vi.spyOn(subscriptionApi, 'uncancel').mockRejectedValue(new ApiError('raw server text', 409, 'SUBSCRIPTION_VERSION_CONFLICT'));
    await renderCard(detail({ actions: { ...ALL_ACTIONS, uncancel: true } }));
    await click(await screen.findByTestId('action-uncancel'));
    const dlg = await screen.findByTestId('uncancel-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Customer changed their mind');
    await click(within(dlg).getByTestId('reason-confirm'));
    const err = await within(dlg).findByTestId('dialog-error');
    expect(err).toHaveAttribute('role', 'alert');
    expect(err).toHaveTextContent('changed while you were working');
    expect(err).not.toHaveTextContent('raw server text');
  });
});

describe('complimentary', () => {
  it('grants N months only after the reason and the explicit confirmation, with an idempotency key', async () => {
    const comp = vi.spyOn(subscriptionApi, 'complimentary').mockResolvedValue(result(detail()));
    await renderCard(detail());
    await click(await screen.findByTestId('action-complimentary'));
    const dlg = await screen.findByTestId('complimentary-dialog');
    await type(within(dlg).getByTestId('complimentary-months'), '3');
    await type(within(dlg).getByTestId('reason-input'), 'Outage goodwill');
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();
    expect(within(dlg).getByLabelText(/3 free months/)).toBeInTheDocument();
    await click(within(dlg).getByTestId('control-confirm'));
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(comp).toHaveBeenCalledTimes(1));
    expect(comp).toHaveBeenCalledWith('biz-1', { months: 3, reason: 'Outage goodwill', lock_version: 4 }, expect.stringMatching(/^ui-/));
    expect(await screen.findByTestId('subscription-live')).toHaveTextContent('3 free months granted');
  });
});

describe('scheduled plan change', () => {
  it('previews the price difference, enforces notice, requires confirmation and posts the confirmed delta', async () => {
    const prev = vi.spyOn(subscriptionApi, 'planChangePreview').mockResolvedValue(preview());
    const schedule = vi.spyOn(subscriptionApi, 'schedulePlanChange').mockResolvedValue(result(detail()));
    await renderCard(detail());
    await click(await screen.findByTestId('action-schedule'));
    const dlg = await screen.findByTestId('schedule-dialog');
    await waitFor(() => expect(within(dlg).getAllByRole('option').length).toBe(2));    // current version is not offered
    await type(within(dlg).getByTestId('schedule-version'), 'v-pro');
    expect(await within(dlg).findByTestId('plan-change-preview')).toHaveTextContent('Upgrade: +Rs. 3,000 per month');
    expect(prev).toHaveBeenCalledWith('biz-1', 'v-pro', false);
    await waitFor(() => expect(within(dlg).getByTestId('schedule-day')).toHaveValue('2027-02-01'));

    await type(within(dlg).getByTestId('schedule-day'), '2027-01-02');
    expect(await within(dlg).findByTestId('too-soon')).toBeInTheDocument();
    await type(within(dlg).getByTestId('reason-input'), 'Upgrade agreed');
    await click(within(dlg).getByTestId('control-confirm'));
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();                  // too soon
    await type(within(dlg).getByTestId('schedule-day'), '2027-02-01');
    expect(within(dlg).getByTestId('reason-confirm')).toBeEnabled();
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(schedule).toHaveBeenCalledTimes(1));
    expect(schedule).toHaveBeenCalledWith('biz-1', {
      plan_version_id: 'v-pro', effective_start: '2027-02-01T00:00:00.000Z', reason: 'Upgrade agreed', lock_version: 4, confirm_price_delta_minor: 300000, consent_reference: undefined,
    }, expect.any(String));
  });

  it('a recorded customer consent shortens the notice but needs a reference', async () => {
    const prev = vi.spyOn(subscriptionApi, 'planChangePreview').mockImplementation(async (_b, _v, consent) => preview(consent ? { earliest_effective_start: '2026-12-09T12:00:00.000Z' } : {}));
    const schedule = vi.spyOn(subscriptionApi, 'schedulePlanChange').mockResolvedValue(result(detail()));
    await renderCard(detail());
    await click(await screen.findByTestId('action-schedule'));
    const dlg = await screen.findByTestId('schedule-dialog');
    await waitFor(() => expect(within(dlg).getAllByRole('option').length).toBe(2));
    await type(within(dlg).getByTestId('schedule-version'), 'v-pro');
    await within(dlg).findByTestId('plan-change-preview');
    await click(within(dlg).getByTestId('schedule-consent'));
    await waitFor(() => expect(prev).toHaveBeenLastCalledWith('biz-1', 'v-pro', true));
    await within(dlg).findByTestId('schedule-consent-ref');
    await type(within(dlg).getByTestId('schedule-day'), '2026-12-20');
    await type(within(dlg).getByTestId('reason-input'), 'Customer asked by phone');
    await click(within(dlg).getByTestId('control-confirm'));
    expect(within(dlg).getByTestId('reason-confirm')).toBeDisabled();                  // no reference yet
    await type(within(dlg).getByTestId('schedule-consent-ref'), 'WA-4471');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(schedule).toHaveBeenCalledTimes(1));
    expect(schedule.mock.calls[0][1]).toMatchObject({ effective_start: dayToIso('2026-12-20'), consent_reference: 'WA-4471' });
  });

  it('a downgrade shows a negative difference', () => {
    expect(priceDeltaLabel(-300000)).toBe('-Rs. 3,000 per month');
    expect(priceDeltaLabel(0)).toBe('no change in price');
  });

  it('cancels a scheduled change with a reason', async () => {
    const del = vi.spyOn(subscriptionApi, 'cancelPlanChange').mockResolvedValue(result(detail()));
    await renderCard(detail({ subscription: sub({ scheduled_change: { plan_version: pro, effective_period_start: '2027-02-01T00:00:00Z', notice_at: '2026-12-05T00:00:00Z', price_delta_minor: 300000 } }), actions: { ...ALL_ACTIONS, cancel_plan_change: true, schedule_plan_change: false } }));
    await click(await screen.findByTestId('action-unschedule'));
    const dlg = await screen.findByTestId('unschedule-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Customer declined');
    await click(within(dlg).getByTestId('reason-confirm'));
    await waitFor(() => expect(del).toHaveBeenCalledWith('biz-1', { reason: 'Customer declined', lock_version: 4 }, expect.any(String)));
  });
});

describe('keyboard and focus', () => {
  it('Escape closes a dialog without acting and focus returns to the button that opened it', async () => {
    const comp = vi.spyOn(subscriptionApi, 'complimentary').mockResolvedValue(result(detail()));
    await renderCard(detail());
    const opener = await screen.findByTestId('action-complimentary');
    opener.focus();
    await click(opener);
    const dlg = await screen.findByTestId('complimentary-dialog');
    expect(dlg).toHaveAttribute('role', 'dialog');
    await act(async () => { fireEvent.keyDown(dlg, { key: 'Escape' }); });
    await waitFor(() => expect(screen.queryByTestId('complimentary-dialog')).toBeNull());
    await waitFor(() => expect(document.activeElement).toBe(opener));
    expect(comp).not.toHaveBeenCalled();
  });

  it('submits a dialog form with Enter semantics only when it is valid (double submit is locked)', async () => {
    let release: (r: CommandResult) => void = () => {};
    const uncancel = vi.spyOn(subscriptionApi, 'uncancel').mockImplementation(() => new Promise((res) => { release = res; }));
    await renderCard(detail({ actions: { ...ALL_ACTIONS, uncancel: true } }));
    await click(await screen.findByTestId('action-uncancel'));
    const dlg = await screen.findByTestId('uncancel-dialog');
    await type(within(dlg).getByTestId('reason-input'), 'Customer changed their mind');
    const form = dlg.querySelector('form')!;
    await act(async () => { fireEvent.submit(form); fireEvent.submit(form); });
    expect(uncancel).toHaveBeenCalledTimes(1);
    await act(async () => { release(result(detail())); });
  });
});

describe('error mapping', () => {
  it('maps every new code to readable text', () => {
    for (const code of ['COMMERCIAL_MODEL_TRANSITION_PENDING', 'SUBSCRIPTION_VERSION_CONFLICT', 'SUBSCRIPTION_CLOSED', 'SUBSCRIPTION_ALREADY_CURRENT', 'PLAN_CHANGE_NOTICE_TOO_SHORT', 'PLAN_CHANGE_TOO_EARLY', 'PLAN_CHANGE_PRICE_CONFIRMATION_MISMATCH', 'IDEMPOTENCY_KEY_REUSED', 'PLAN_CHANGE_ALREADY_SCHEDULED']) {
      const info = mapSubscriptionError(new ApiError('raw', 409, code));
      expect(info.message).not.toBe('raw');
      expect(info.code).toBe(code);
    }
  });
});
