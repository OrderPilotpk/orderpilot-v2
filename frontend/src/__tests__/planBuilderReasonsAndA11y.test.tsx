// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, renderHook, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { PlanEditorSheet } from '../features/superadmin/finance/plans/PlanEditorSheet';
import { PlanFeaturePicker } from '../features/superadmin/finance/plans/PlanFeaturePicker';
import { PlanPricingCard } from '../features/superadmin/finance/plans/PlanPricingCard';
import { useRestoreFocus } from '../features/superadmin/finance/plans/useRestoreFocus';
import { automaticKeys, dependencyBlocker, featureUiState, groupFeatures } from '../features/superadmin/finance/plans/planLogic';
import type { CatalogFeature, PlanCatalog } from '../features/superadmin/finance/plans/planTypes';

/**
 * Unavailable-feature reasons, "never advertise what is not offered", and the keyboard/screen-reader wiring of the editor.
 * The catalog here is a synthetic, contract-shaped payload (docs/billing/PLAN_BUILDER_API.md): no real plan data.
 */
const f = (over: Partial<CatalogFeature> & { key: string }): CatalogFeature => ({
  label: over.key, description: null, class: 'configurable', depends_on: [], plan_selectable: true, always_included: false, implemented: true, advertised: true, unavailable_reason: null, ...over,
});

const catalog: PlanCatalog = {
  currency: 'PKR', interval: 'month', publication_enabled: true,
  features: [
    f({ key: 'menu', label: 'Menu', class: 'mandatory', plan_selectable: false, always_included: true }),
    f({ key: 'assistant', label: 'Assistant' }),
    f({ key: 'faq', label: 'FAQ', depends_on: ['assistant'] }),
    f({ key: 'orphan', label: 'Needs a hidden thing', depends_on: ['hidden'] }),
    f({ key: 'hidden', label: 'Hidden dependency', class: 'opt_in', plan_selectable: false, advertised: false, unavailable_reason: { code: 'opt_in', message: 'Opt-in: switched on per restaurant.' } }),
    f({ key: 'unreleased', label: 'Unreleased', plan_selectable: false, unavailable_reason: { code: 'not_yet_enforced', message: 'Not yet enforced: a gate is missing.' } }),
    f({ key: 'voice', label: 'Voice notes', class: 'included', plan_selectable: false, always_included: true, advertised: false, unavailable_reason: { code: 'not_offered', message: 'Not offered: the assistant does not transcribe voice notes.' }, description: 'Not offered: placeholder.' }),
    f({ key: 'broadcast', label: 'Broadcast', class: 'unavailable', plan_selectable: false, implemented: false, advertised: false, unavailable_reason: { code: 'unavailable', message: 'Not available: not built yet.' } }),
  ],
  limits: [{ key: 'runs', label: 'Runs per day', description: null, unit: 'runs', min: 1, max: 100, selectable: true }],
};

const wrap = (ui: React.ReactElement) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>
);

beforeEach(() => {
  (globalThis as { ResizeObserver?: unknown }).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('why a feature cannot be chosen (from catalog data)', () => {
  it('maps every blocked class to a state with the catalog reason', () => {
    const state = (key: string) => featureUiState(catalog.features.find((x) => x.key === key)!);
    expect(state('hidden')).toMatchObject({ state: 'per-restaurant', reason: 'Opt-in: switched on per restaurant.', locked: true, included: false });
    expect(state('unreleased')).toMatchObject({ state: 'not-selectable-yet', reason: 'Not yet enforced: a gate is missing.', locked: true, included: false });
    expect(state('voice')).toMatchObject({ state: 'not-offered', label: 'Not offered yet', included: false });
    expect(state('broadcast')).toMatchObject({ state: 'unavailable', reason: 'Not available: not built yet.' });
    expect(state('assistant')).toMatchObject({ state: 'toggle', reason: null });
  });

  it('groups features by what the administrator can do', () => {
    const groups = Object.fromEntries(groupFeatures(catalog).map((g) => [g.cls, g.features.map((x) => x.key)]));
    expect(groups.always).toEqual(['menu']);
    expect(groups.choose).toEqual(['assistant', 'faq', 'orphan']);
    expect(groups.blocked).toEqual(['hidden', 'unreleased', 'voice', 'broadcast']);
  });

  it('a dependency that cannot be chosen is reported as the reason and the switch is disabled', () => {
    const orphan = catalog.features.find((x) => x.key === 'orphan')!;
    expect(dependencyBlocker(catalog, orphan, [])).toMatch(/needs Hidden dependency, which cannot be chosen/);
    expect(dependencyBlocker(catalog, catalog.features.find((x) => x.key === 'faq')!, [])).toBeNull();   // assistant can be switched on with it
    render(<PlanFeaturePicker catalog={catalog} selected={[]} onToggle={() => {}} />);
    expect((screen.getByTestId('feature-switch-orphan') as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByTestId('feature-reason-orphan').textContent).toMatch(/cannot be chosen for a plan/);
  });

  it('shows each reason as text and binds it to the disabled switch', () => {
    render(<PlanFeaturePicker catalog={catalog} selected={[]} onToggle={() => {}} />);
    for (const [key, text] of [['hidden', 'Opt-in'], ['unreleased', 'Not yet enforced'], ['voice', 'Not offered'], ['broadcast', 'Not available']] as const) {
      const sw = screen.getByTestId(`feature-switch-${key}`);
      expect((sw as HTMLButtonElement).disabled).toBe(true);
      expect(screen.getByTestId(`feature-reason-${key}`).textContent).toContain(text);
      expect(sw.getAttribute('aria-describedby')).toContain(`feature-${key}-reason`);
    }
    // placeholder descriptions of features that are not offered are not repeated next to the reason
    expect(screen.queryByText('Not offered: placeholder.')).toBeNull();
  });
});

describe('never advertise what is not offered (preview)', () => {
  it('lists mandatory and chosen features only: not voice, not opt-in, not unavailable, not an unreleased configurable', () => {
    expect(automaticKeys(catalog)).toEqual(['menu']);
    render(<PlanPricingCard catalog={catalog} input={{ name: 'X', description: '', priceMinor: 100, features: ['assistant', 'voice', 'broadcast', 'hidden', 'unreleased'], limits: {}, isRecommended: false }} />);
    const text = screen.getByTestId('preview-features').textContent!;
    expect(text).toContain('Menu');
    expect(text).toContain('Assistant');
    for (const label of ['Voice notes', 'Broadcast', 'Hidden dependency', 'Unreleased']) expect(text).not.toContain(label);
  });
});

describe('editor keyboard and screen-reader wiring', () => {
  it('labels contain only the label text; an error sets aria-invalid, aria-describedby and moves focus to the first invalid field', async () => {
    render(wrap(<PlanEditorSheet catalog={catalog} plan={null} open onClose={() => {}} onPublish={() => {}} canPublishNow />));
    const slug = screen.getByLabelText('Slug') as HTMLInputElement;
    expect(slug.labels?.[0].textContent).toBe('Slug');   // the hint is not part of the accessible name
    await act(async () => { fireEvent.click(screen.getByTestId('editor-save')); });
    const internal = document.getElementById('plan-internal-name')!;
    expect(internal.getAttribute('aria-invalid')).toBe('true');
    const errorId = internal.getAttribute('aria-describedby')!.split(' ').find((id) => id.endsWith('-error'))!;
    expect(document.getElementById(errorId)!.getAttribute('role')).toBe('alert');
    expect(document.activeElement).toBe(internal);
    expect(document.getElementById('plan-price')!.getAttribute('aria-invalid')).toBe('true');
    const describedBy = slug.getAttribute('aria-describedby')!;
    expect(describedBy).toContain('plan-slug-hint');
    expect(within(document.getElementById('plan-slug-hint')!.parentElement!).getByText(/kebab-case/)).toBeTruthy();
  });

  it('every visible control in the editor has a short accessible name', () => {
    render(wrap(<PlanEditorSheet catalog={catalog} plan={null} open onClose={() => {}} onPublish={() => {}} canPublishNow />));
    const dialog = screen.getByRole('dialog');
    dialog.querySelectorAll<HTMLElement>('input:not([aria-hidden="true"]), select, textarea, button[role="switch"]').forEach((el) => {
      const name = el.getAttribute('aria-label') || (el as HTMLInputElement).labels?.[0]?.textContent?.trim() || '';
      expect(name, `control ${el.id || el.tagName}`).not.toBe('');
      expect(name.length, `control ${el.id || el.tagName}: "${name}"`).toBeLessThan(60);
    });
  });
});

describe('useRestoreFocus (dialogs opened by state have no Radix Trigger)', () => {
  it('returns focus to the control that opened the dialog, and to the fallback when it is gone', () => {
    document.body.innerHTML = '<button id="opener">open</button><button id="fallback">fallback</button><div role="dialog"><button id="inside">in</button></div>';
    const { result } = renderHook(() => useRestoreFocus('#fallback'));
    document.getElementById('opener')!.focus();
    result.current.remember();
    document.getElementById('inside')!.focus();
    result.current.remember();   // focus inside a dialog must not replace the opener
    const event = new Event('focus', { cancelable: true });
    result.current.onCloseAutoFocus(event);
    expect(event.defaultPrevented).toBe(true);
    expect(document.activeElement?.id).toBe('opener');

    document.getElementById('opener')!.remove();
    result.current.onCloseAutoFocus(new Event('focus', { cancelable: true }));
    expect(document.activeElement?.id).toBe('fallback');
  });
});
