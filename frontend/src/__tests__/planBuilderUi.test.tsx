// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { PlanBuilder } from '../features/superadmin/finance/plans/PlanBuilder';
import { PlanEditorSheet } from '../features/superadmin/finance/plans/PlanEditorSheet';
import { PlanReasonDialog } from '../features/superadmin/finance/plans/PlanReasonDialog';
import { planApi } from '../features/superadmin/finance/plans/planApi';
import type { PlanCatalog } from '../features/superadmin/finance/plans/planTypes';
import { catalogFixture, plansFixture } from '../../e2e/plan-builder/fixtures';

/** Minimal stand-in for user-event (not installed in this repo): click and type via DOM events. */
const userEvent = {
  setup: () => ({
    click: async (el: Element) => { await act(async () => { fireEvent.click(el); }); },
    type: async (el: Element, text: string) => { const input = el as HTMLInputElement; await act(async () => { fireEvent.change(input, { target: { value: input.value + text } }); }); },
  }),
};

const wrap = (ui: React.ReactElement) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>
);

beforeEach(() => {
  (globalThis as { ResizeObserver?: unknown }).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  vi.spyOn(planApi, 'catalog').mockResolvedValue(catalogFixture(true) as unknown as PlanCatalog);
  vi.spyOn(planApi, 'list').mockResolvedValue(plansFixture() as never);
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('plan list', () => {
  it('renders badges and the price, and shows an em dash (never a count) for null subscribers', async () => {
    render(wrap(<PlanBuilder />));
    const rows = await screen.findAllByTestId('plan-row');
    expect(rows).toHaveLength(4);
    const growth = rows.find((r) => r.getAttribute('data-plan-id') === 'p2')!;
    expect(within(growth).getByTestId('plan-price').textContent).toContain('Rs. 5,000');
    expect(within(growth).getByTestId('plan-draft-price').textContent).toContain('Rs. 5,500');
    expect(within(growth).getByTestId('badge-recommended')).toBeTruthy();
    expect(within(growth).getByTestId('badge-draft-ahead')).toBeTruthy();
    for (const row of rows) expect(within(row).getByTestId('plan-subscribers').textContent).toBe('—');
    expect(within(rows.find((r) => r.getAttribute('data-plan-id') === 'p4')!).getByTestId('badge-status').textContent).toBe('Archived');
    expect(screen.queryByTestId('publication-off')).toBeNull();
  });

  it('with publication switched off: explains it and disables Publish, while drafts stay editable', async () => {
    vi.spyOn(planApi, 'catalog').mockResolvedValue(catalogFixture(false) as unknown as PlanCatalog);
    render(wrap(<PlanBuilder />));
    expect((await screen.findByTestId('publication-off')).textContent).toMatch(/Publishing is switched off on this server/);
    const growth = (await screen.findAllByTestId('plan-row')).find((r) => r.getAttribute('data-plan-id') === 'p2')!;
    expect((within(growth).getByRole('button', { name: /^Publish/ }) as HTMLButtonElement).disabled).toBe(true);
    expect((within(growth).getByRole('button', { name: 'Edit draft' }) as HTMLButtonElement).disabled).toBe(false);
    expect((screen.getByTestId('new-plan') as HTMLButtonElement).disabled).toBe(false);
  });

  it('with publication on, Publish is enabled and its dialog needs a reason', async () => {
    const publish = vi.spyOn(planApi, 'publish').mockResolvedValue(plansFixture()[1] as never);
    const user = userEvent.setup();
    render(wrap(<PlanBuilder />));
    const growth = (await screen.findAllByTestId('plan-row')).find((r) => r.getAttribute('data-plan-id') === 'p2')!;
    await user.click(within(growth).getByRole('button', { name: /^Publish/ }));
    const dialog = await screen.findByTestId('publish-dialog');
    expect(within(dialog).getByTestId('publish-summary').textContent).toContain('Features added: Knowledge and FAQs');
    const confirm = within(dialog).getByTestId('reason-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await user.type(within(dialog).getByTestId('reason-input'), '   ');
    expect(confirm.disabled).toBe(true);
    await user.type(within(dialog).getByTestId('reason-input'), 'Raise price and add FAQs');
    expect(confirm.disabled).toBe(false);
    await user.click(confirm);
    await waitFor(() => expect(publish).toHaveBeenCalledWith('p2', 'p2v3', 'Raise price and add FAQs'));
  });

  it('shows a readable message for a server publish rejection', async () => {
    const { ApiError } = await import('../api/http');
    vi.spyOn(planApi, 'publish').mockRejectedValue(new ApiError('x', 422, 'PLAN_FEATURE_DEPENDENCY_MISSING', { missing: [{ feature: 'knowledge_faqs', requires: ['ai_bot'] }] }));
    const user = userEvent.setup();
    render(wrap(<PlanBuilder />));
    const growth = (await screen.findAllByTestId('plan-row')).find((r) => r.getAttribute('data-plan-id') === 'p2')!;
    await user.click(within(growth).getByRole('button', { name: /^Publish/ }));
    const dialog = await screen.findByTestId('publish-dialog');
    await user.type(within(dialog).getByTestId('reason-input'), 'go');
    await user.click(within(dialog).getByTestId('reason-confirm'));
    expect((await within(dialog).findByTestId('dialog-error')).textContent).toContain('Knowledge and FAQs needs WhatsApp AI assistant.');
  });

  it('shows the empty and error states', async () => {
    vi.spyOn(planApi, 'list').mockResolvedValue([]);
    const { unmount } = render(wrap(<PlanBuilder />));
    expect(await screen.findByTestId('plans-empty')).toBeTruthy();
    unmount();
    vi.spyOn(planApi, 'list').mockRejectedValue(new Error('boom'));
    render(wrap(<PlanBuilder />));
    expect(await screen.findByTestId('plans-error')).toBeTruthy();
  });
});

describe('plan reason dialog', () => {
  it('cannot be confirmed without a reason', async () => {
    const onConfirm = vi.fn();
    const user = userEvent.setup();
    render(<PlanReasonDialog open title="Archive" description="d" confirmLabel="Archive plan" onCancel={() => {}} onConfirm={onConfirm} />);
    const confirm = screen.getByTestId('reason-confirm') as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    await user.type(screen.getByTestId('reason-input'), 'Retired');
    await user.click(confirm);
    expect(onConfirm).toHaveBeenCalledWith('Retired');
  });
});

describe('editor sheet states from the catalog', () => {
  const catalog = catalogFixture(true) as unknown as PlanCatalog;
  it('renders locked, toggle, not-yet-selectable, per-restaurant and unavailable features; only toggles are operable', () => {
    render(wrap(<PlanEditorSheet catalog={catalog} plan={null} open onClose={() => {}} onPublish={() => {}} canPublishNow />));
    const sw = (key: string) => screen.getByTestId(`feature-switch-${key}`) as HTMLButtonElement;
    expect(sw('orders').disabled).toBe(true);
    expect(sw('orders').getAttribute('aria-checked')).toBe('true');
    expect(screen.getByTestId('feature-note-orders').textContent).toBe('Always included');
    expect(screen.getByTestId('feature-note-menu').textContent).toBe('Included');
    expect(sw('ai_bot').disabled).toBe(false);
    expect(sw('ai_bot').getAttribute('aria-checked')).toBe('false');
    expect(sw('reports').disabled).toBe(true);
    expect(screen.getByTestId('feature-note-reports').textContent).toBe('Not available to choose yet');
    expect(sw('custom_domain').disabled).toBe(true);
    expect(sw('custom_domain').getAttribute('aria-checked')).toBe('false');
    expect(screen.getByTestId('feature-note-custom_domain').textContent).toBe('Set per restaurant by the platform team');
    expect(sw('multi_branch').disabled).toBe(true);
    expect(screen.getByTestId('feature-note-multi_branch').textContent).toBe('Not available yet');
    // limits: only the selectable one
    expect(screen.getByTestId('limit-ai_daily_runs')).toBeTruthy();
    expect(screen.queryByTestId('limit-internal_cap')).toBeNull();
  });

  it('live preview mirrors the form and toggling a feature brings in its dependencies', async () => {
    const user = userEvent.setup();
    render(wrap(<PlanEditorSheet catalog={catalog} plan={null} open onClose={() => {}} onPublish={() => {}} canPublishNow />));
    await user.type(screen.getByTestId('field-name'), 'Preview name');
    await user.type(screen.getByTestId('field-price'), '1500.50');
    await user.click(screen.getByTestId('feature-switch-knowledge_faqs'));
    const preview = screen.getByTestId('plan-preview');
    expect(within(preview).getByTestId('preview-name').textContent).toBe('Preview name');
    expect(within(preview).getByTestId('preview-price').textContent).toContain('Rs. 1,500.50');
    const features = within(preview).getByTestId('preview-features').textContent!;
    for (const label of ['Order management', 'Menu management', 'Knowledge and FAQs', 'WhatsApp AI assistant', 'Catalog sync', 'WhatsApp connection']) expect(features).toContain(label);
    expect(features).not.toContain('Custom domain');
    expect(screen.getByTestId('toggle-note').textContent).toContain('Also turned on');
    // cannot turn a needed dependency off
    await user.click(screen.getByTestId('feature-switch-ai_bot'));
    expect(screen.getByTestId('toggle-note').textContent).toMatch(/needed by Knowledge and FAQs/);
    expect(screen.getByTestId('feature-switch-ai_bot').getAttribute('aria-checked')).toBe('true');
  });

  it('disables "Publish this draft" when publication is off', () => {
    const plan = plansFixture()[2] as never;
    render(wrap(<PlanEditorSheet catalog={catalog} plan={plan} open onClose={() => {}} onPublish={() => {}} canPublishNow={false} />));
    expect((screen.getByTestId('editor-publish') as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByTestId('editor-save') as HTMLButtonElement).disabled).toBe(false);
  });
});
