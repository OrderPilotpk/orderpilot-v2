// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from '../api/http';
import { BillingModePanel } from '../features/superadmin/finance/transitions/BillingModePanel';
import { transitionApi } from '../features/superadmin/finance/transitions/transitionApi';
import { mapModelError, targetFor } from '../features/superadmin/finance/transitions/transitionLogic';
import type { BillingModelHistory, Readiness, TransitionRow } from '../features/superadmin/finance/transitions/transitionTypes';


// Minimal DOM matchers (the project does not ship jest-dom).
interface DomMatchers<R = unknown> {
  toHaveTextContent(expected: string | RegExp): R; toHaveAttribute(name: string, value?: string): R; toBeInTheDocument(): R;
  toBeDisabled(): R; toBeEnabled(): R; toBeRequired(): R;
}
declare module 'vitest' { interface Assertion<T = any> extends DomMatchers<T> {} interface AsymmetricMatchersContaining extends DomMatchers {} }
expect.extend({
  toHaveTextContent(el: HTMLElement, expected: string | RegExp) {
    const text = (el.textContent ?? '').replace(/\s+/g, ' ');
    const pass = typeof expected === 'string' ? text.includes(expected) : expected.test(text);
    return { pass, message: () => `expected text "${text}" ${pass ? 'not ' : ''}to match ${String(expected)}` };
  },
  toHaveAttribute(el: HTMLElement, name: string, value?: string) {
    const actual = el.getAttribute(name);
    const pass = value === undefined ? actual !== null : actual === value;
    return { pass, message: () => `expected attribute ${name}=${String(value)} but got ${String(actual)}` };
  },
  toBeInTheDocument(el: HTMLElement) { const pass = !!el && el.ownerDocument.contains(el); return { pass, message: () => 'expected element in document' }; },
  toBeDisabled(el: HTMLElement) { const pass = (el as HTMLButtonElement).disabled === true; return { pass, message: () => 'expected disabled' }; },
  toBeEnabled(el: HTMLElement) { const pass = (el as HTMLButtonElement).disabled === false; return { pass, message: () => 'expected enabled' }; },
  toBeRequired(el: HTMLElement) { const pass = (el as HTMLTextAreaElement).required === true; return { pass, message: () => 'expected required' }; },
});

const enabled = async (id: string) => { const el = await screen.findByTestId(id); await waitFor(() => expect((el as HTMLButtonElement).disabled).toBe(false)); return el; };
const click = async (el: Element) => { await act(async () => { fireEvent.click(el); }); };
const type = async (el: Element, value: string) => { await act(async () => { fireEvent.change(el, { target: { value } }); }); };
const wrap = (ui: React.ReactElement) => <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{ui}</QueryClientProvider>;

const history = (over: Partial<BillingModelHistory> = {}): BillingModelHistory => ({
  business_id: 'biz-1', current_model: 'payg', transitions_enabled: true, history: [], transitions: [], pending: null, subscription: null, paid_boundary: null,
  plan_versions: [{ id: 'pv-1', name: 'Growth', version: 2, price_minor: 500000, currency: 'PKR' }], ...over,
});
const ready = (over: Partial<Readiness> = {}): Readiness => ({
  business_id: 'biz-1', from_model: 'payg', to_model: 'monthly_subscription', when: '2027-02-10T09:00:00Z', scheduled: false, eligible: true, blockers: [], advisories: [],
  default_effective_at: null, checked_at: '2027-02-10T09:00:00Z', transitions_enabled: true, ...over,
});
const row = (over: Partial<TransitionRow> = {}): TransitionRow => ({
  id: 't-1', business_id: 'biz-1', from_model: 'monthly_subscription', to_model: 'payg', kind: 'scheduled', status: 'scheduled', is_pending: true, effective_at: '2027-02-20T09:00:00Z', pricing_choice: 'payg_terms',
  plan_version_id: null, subscription_id: 's-1', reason: 'Leaving at the end of the paid period', lock_version: 3, blocked_reasons: null, blocked_at: null, block_attempts: 0, recovery_notes: null,
  executed_at: null, cancelled_at: null, cancel_reason: null, superseded_at: null, supersede_reason: null, created_at: '2027-02-10T09:00:00Z', recovery: null, ...over,
});
const blockedRow = (over: Partial<TransitionRow> = {}): TransitionRow => row({
  status: 'blocked', block_attempts: 1, blocked_reasons: [{ code: 'IN_PROGRESS_ORDERS', message: 'Orders are still in progress.', count: 2 }], recovery_notes: 'Resolve the listed blockers, then retry.',
  recovery: { subscription_lapsed: false, note: null, actions: [
    { action: 'retry', available: false, description: 'Not yet: resolve the blockers first.' }, { action: 'reschedule', available: true, description: 'Move it to the current end of the paid period.' },
    { action: 'cancel', available: true, description: 'Keep the restaurant on the monthly model.' }, { action: 'switch_now', available: true, description: 'Cancel and switch now.' }] }, ...over,
});
const monthlyHistory = (pending: TransitionRow | null = null, over: Partial<BillingModelHistory> = {}) => history({
  current_model: 'monthly_subscription', paid_boundary: '2027-02-20T09:00:00Z', pending,
  history: [{ id: 'h-1', sequence: 1, model: 'monthly_subscription', previous_model: 'payg', effective_from: '2027-01-01T00:00:00Z', source: 'transition_immediate', reason: 'Owner asked', grace_granted: true }], ...over,
});

beforeEach(() => {
  (globalThis as { ResizeObserver?: unknown }).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  vi.spyOn(transitionApi, 'history').mockResolvedValue(history());
  vi.spyOn(transitionApi, 'readiness').mockResolvedValue(ready());
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('BillingModePanel', () => {
  it('shows the current model and history, and a ready restaurant can be switched with an explicit, idempotent dialog', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(history({ history: [{ id: 'h-0', sequence: 1, model: 'payg', previous_model: null, effective_from: '2026-12-01T00:00:00Z', source: 'new', reason: null, grace_granted: null }] }));
    const switchNow = vi.spyOn(transitionApi, 'switchNow').mockResolvedValue(row({ id: 't-9', status: 'executed', kind: 'immediate', from_model: 'payg', to_model: 'monthly_subscription' }));
    render(wrap(<BillingModePanel businessId="biz-1" />));

    expect(await screen.findByTestId('current-model')).toHaveTextContent('Pay as you go');
    expect(screen.getByTestId('model-history')).toBeInTheDocument();
    expect(await screen.findByText(/Ready: nothing blocks/)).toBeInTheDocument();

    await click(screen.getByTestId('open-switch'));
    const dialog = await screen.findByTestId('switch-dialog');
    expect(within(dialog).getByTestId('switch-effects')).toHaveTextContent(/Wallet balances are never debited/);
    const confirm = within(dialog).getByTestId('switch-confirm');
    expect(confirm).toBeDisabled();                                                     // no reason yet
    await type(within(dialog).getByTestId('reason-input'), 'ok');
    expect(confirm).toBeDisabled();                                                     // too short
    await type(within(dialog).getByTestId('reason-input'), 'Owner asked for the monthly plan');
    expect(confirm).toBeEnabled();
    await click(confirm);
    await click(confirm);                                                               // a double click sends one request
    await waitFor(() => expect(switchNow).toHaveBeenCalledTimes(1));
    const [, body] = switchNow.mock.calls[0];
    expect(body).toMatchObject({ to: 'monthly_subscription', reason: 'Owner asked for the monthly plan', plan_version_id: 'pv-1' });
    expect(typeof body.idempotency_key).toBe('string');
    expect(body.idempotency_key.length).toBeGreaterThan(8);
    expect(await screen.findByTestId('billing-model-live')).toHaveTextContent('Billing model changed to Monthly subscription');
  });

  it('lists every blocker, including a running add-on with its feature and end date, and disables the switch', async () => {
    vi.spyOn(transitionApi, 'readiness').mockResolvedValue(ready({ eligible: false, blockers: [
      { code: 'IN_PROGRESS_ORDERS', message: 'Orders are still in progress.', count: 3 },
      { code: 'PENDING_TOPUPS', message: 'A wallet top-up is waiting for verification.', count: 1 },
      { code: 'ACTIVE_PURCHASED_ADDON', message: 'A purchased add-on is still running.', count: 1, details: { addons: [{ sku: 'table_qr', features: ['table_ordering'], period_ends_at: '2027-03-02T00:00:00Z' }] } },
    ] }));
    render(wrap(<BillingModePanel businessId="biz-1" />));

    const list = await screen.findByTestId('blocker-list');
    expect(within(list).getAllByTestId('blocker')).toHaveLength(3);
    expect(screen.getByText(/3 blockers must be cleared first/)).toBeInTheDocument();
    expect(within(list).getByTestId('addon-blocker')).toHaveTextContent('table_ordering: runs until');
    expect(screen.getByTestId('open-switch')).toBeDisabled();
  });

  it('shows the server blockers inside the dialog when the server refuses the switch, and keeps the dialog open', async () => {
    vi.spyOn(transitionApi, 'switchNow').mockRejectedValue(new ApiError('The billing model cannot be changed yet.', 409, 'COMMERCIAL_MODEL_NOT_READY', { blockers: [{ code: 'IN_PROGRESS_ORDERS', message: 'x', count: 1 }] }));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    await screen.findByText(/Ready: nothing blocks/);
    await click(screen.getByTestId('open-switch'));
    const dialog = await screen.findByTestId('switch-dialog');
    await type(within(dialog).getByTestId('reason-input'), 'Owner asked for the monthly plan');
    await click(within(dialog).getByTestId('switch-confirm'));
    const error = await within(dialog).findByTestId('dialog-error');
    expect(error).toHaveAttribute('data-code', 'COMMERCIAL_MODEL_NOT_READY');
    expect(within(error).getByTestId('dialog-blockers')).toHaveTextContent('Orders are in progress');
    expect(screen.getByTestId('switch-dialog')).toBeInTheDocument();
  });

  it('PAYG target asks for a pricing choice, not a plan version', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory());
    vi.spyOn(transitionApi, 'readiness').mockResolvedValue(ready({ from_model: 'monthly_subscription', to_model: 'payg' }));
    const switchNow = vi.spyOn(transitionApi, 'switchNow').mockResolvedValue(row({ status: 'executed', kind: 'immediate' }));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    await click(await enabled('open-switch'));
    const dialog = await screen.findByTestId('switch-dialog');
    expect(within(dialog).queryByTestId('plan-version-select')).toBeNull();
    await click(within(dialog).getByLabelText(/Keep the restaurant/));
    await type(within(dialog).getByTestId('reason-input'), 'Restaurant wants PAYG now');
    await click(within(dialog).getByTestId('switch-confirm'));
    await waitFor(() => expect(switchNow).toHaveBeenCalled());
    expect(switchNow.mock.calls[0][1]).toMatchObject({ to: 'payg', pricing_choice: 'keep_current' });
  });

  it('schedules monthly to PAYG at the end of the paid period', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory());
    vi.spyOn(transitionApi, 'readiness').mockResolvedValue(ready({ from_model: 'monthly_subscription', to_model: 'payg' }));
    const schedule = vi.spyOn(transitionApi, 'schedule').mockResolvedValue(row());
    render(wrap(<BillingModePanel businessId="biz-1" />));
    await click(await enabled('open-schedule'));
    const dialog = await screen.findByTestId('switch-dialog');
    expect(dialog).toHaveTextContent(/No renewal invoice is issued for that date/);
    await type(within(dialog).getByTestId('reason-input'), 'Leaving at the end of the period');
    await click(within(dialog).getByTestId('switch-confirm'));
    await waitFor(() => expect(schedule).toHaveBeenCalledTimes(1));
    expect(schedule.mock.calls[0][1]).toMatchObject({ pricing_choice: 'payg_terms', reason: 'Leaving at the end of the period' });
  });

  it('a scheduled transition card explains the renewal skip and cancels with the lock version', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory(row()));
    const cancel = vi.spyOn(transitionApi, 'cancel').mockResolvedValue(row({ status: 'cancelled', is_pending: false }));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    const card = await screen.findByTestId('pending-transition');
    expect(card).toHaveAttribute('data-status', 'scheduled');
    expect(within(card).getByTestId('renewal-skip-note')).toHaveTextContent('No renewal invoice is issued');
    expect(screen.getByTestId('open-switch')).toBeDisabled();                         // nothing else while one is pending
    await click(within(card).getByTestId('transition-cancel'));
    const dialog = await screen.findByTestId('cancel-transition-dialog');
    await type(within(dialog).getByTestId('reason-input'), 'Customer stays on monthly');
    await click(within(dialog).getByTestId('reason-confirm'));
    await waitFor(() => expect(cancel).toHaveBeenCalledWith('t-1', { reason: 'Customer stays on monthly', lock_version: 3 }));
  });

  it('a blocked transition shows its reasons and recovery guidance; retry is disabled while the server says it is not ready', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory(blockedRow()));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    const card = await screen.findByTestId('pending-transition');
    expect(card).toHaveAttribute('data-status', 'blocked');
    expect(within(card).getByTestId('transition-blockers')).toHaveTextContent('Orders are in progress');
    expect(within(card).getByTestId('recovery')).toHaveTextContent('it will not retry by itself');
    expect(within(card).getByTestId('recovery-actions')).toHaveTextContent('Cancel and switch now');
    expect(within(card).getByTestId('transition-retry')).toBeDisabled();
    expect(within(card).getByTestId('transition-reschedule')).toBeEnabled();
  });

  it('shows the lapsed-subscription guidance and offers the switch-now fallback that cancels the blocked change', async () => {
    const lapsed = blockedRow({ recovery: { subscription_lapsed: true, note: 'The paid period has ended and no renewal invoice was issued, so the restaurant currently has no active subscription.', actions: [
      { action: 'retry', available: true, description: 'Every blocker is clear.' }, { action: 'reschedule', available: false, description: 'No later date.' }, { action: 'cancel', available: true, description: 'Renewal resumes.' }, { action: 'switch_now', available: true, description: 'Switch now.' }] } });
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory(lapsed));
    const switchNow = vi.spyOn(transitionApi, 'switchNow').mockResolvedValue(row({ status: 'executed' }));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    const card = await screen.findByTestId('pending-transition');
    expect(within(card).getByTestId('lapsed-note')).toHaveTextContent('no renewal invoice was issued');
    expect(within(card).getByTestId('transition-reschedule')).toBeDisabled();
    expect(within(card).getByTestId('transition-retry')).toBeEnabled();
    await click(within(card).getByTestId('transition-switch-now'));
    const dialog = await screen.findByTestId('switch-dialog');
    expect(dialog).toHaveTextContent(/cancels the blocked change and switches immediately/);
    await type(within(dialog).getByTestId('reason-input'), 'Restaurant wants PAYG now');
    await click(within(dialog).getByTestId('switch-confirm'));
    await waitFor(() => expect(switchNow).toHaveBeenCalled());
    expect(switchNow.mock.calls[0][1]).toMatchObject({ to: 'payg', cancel_pending_transition_id: 't-1' });
  });

  it('retry reports remaining blockers without closing the story', async () => {
    const stuck = blockedRow({ recovery: { subscription_lapsed: false, note: null, actions: [{ action: 'retry', available: true, description: 'ok' }, { action: 'reschedule', available: true, description: 'ok' }, { action: 'cancel', available: true, description: 'ok' }, { action: 'switch_now', available: true, description: 'ok' }] } });
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory(stuck));
    vi.spyOn(transitionApi, 'retry').mockRejectedValue(new ApiError('still', 409, 'COMMERCIAL_MODEL_TRANSITION_STILL_BLOCKED', { blockers: [{ code: 'PENDING_SUBSCRIPTION_PAYMENT', message: 'x' }] }));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    await click(await screen.findByTestId('transition-retry'));
    const dialog = await screen.findByTestId('retry-transition-dialog');
    await click(within(dialog).getByTestId('reason-confirm'));
    expect(await within(dialog).findByTestId('dialog-error')).toHaveTextContent('A subscription payment is waiting for verification');
  });

  it('when the server has switching off, changes are disabled but a pending change can still be cancelled', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(monthlyHistory(row(), { transitions_enabled: false }));
    render(wrap(<BillingModePanel businessId="biz-1" />));
    expect(await screen.findByTestId('transitions-disabled-banner')).toHaveTextContent('Switching is switched off');
    expect(screen.getByTestId('open-switch')).toBeDisabled();
    expect(screen.getByTestId('transition-reschedule')).toBeDisabled();
    expect(screen.getByTestId('transition-cancel')).toBeEnabled();
  });

  it('a legacy weekly restaurant offers no switch, and no wording mentions tax', async () => {
    vi.spyOn(transitionApi, 'history').mockResolvedValue(history({ current_model: 'legacy_weekly' }));
    const { container } = render(wrap(<BillingModePanel businessId="biz-1" />));
    expect(await screen.findByTestId('unsupported-source')).toBeInTheDocument();
    expect(screen.queryByTestId('open-switch')).toBeNull();
    expect(container.textContent).not.toMatch(/\b(tax|gst|fbr|vat)\b/i);
  });

  it('dialogs are modal, labelled and closable with the keyboard', async () => {
    render(wrap(<BillingModePanel businessId="biz-1" />));
    await click(await enabled('open-switch'));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText(/Reason/)).toBeRequired();
    expect(within(dialog).getByLabelText(/Plan version/)).toBeInTheDocument();
    await act(async () => { fireEvent.keyDown(dialog, { key: 'Escape' }); });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });
});

describe('transition logic', () => {
  it('maps errors to readable text and extracts blockers', () => {
    const info = mapModelError(new ApiError('x', 409, 'COMMERCIAL_MODEL_NOT_READY', { blockers: [{ code: 'NEGATIVE_WALLET', message: 'm' }] }));
    expect(info.blockers).toHaveLength(1);
    expect(info.message).toMatch(/Every blocker is listed/);
    expect(mapModelError(new ApiError('x', 409, 'COMMERCIAL_MODEL_TRANSITIONS_DISABLED')).disabled).toBe(true);
    expect(mapModelError(new Error('network')).message).toMatch(/Nothing was changed/);
  });

  it('targets the other supported model only', () => {
    expect(targetFor('payg')).toBe('monthly_subscription');
    expect(targetFor('monthly_subscription')).toBe('payg');
    expect(targetFor('legacy_weekly')).toBeNull();
    expect(targetFor(null)).toBeNull();
  });
});
