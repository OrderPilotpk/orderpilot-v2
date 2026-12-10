import { describe, expect, it } from 'vitest';
import { ApiError } from '../api/http';
import {
  diffVersions, describeDiff, featureUiState, mapPlanError, minorToRupeesInput, parseLimits, rupeesToMinor, toggleFeature, validateDependencies, publicationEnabled,
} from '../features/superadmin/finance/plans/planLogic';
import type { PlanCatalog, PlanVersion } from '../features/superadmin/finance/plans/planTypes';
import { catalogFixture, dependencyErrorFixture, plansFixture } from '../../e2e/plan-builder/fixtures';

const catalog = catalogFixture() as unknown as PlanCatalog;

describe('price conversion', () => {
  it('converts rupees to integer minor units', () => {
    expect(rupeesToMinor('5000')).toBe(500000);
    expect(rupeesToMinor('1,500.5')).toBe(150050);
    expect(rupeesToMinor('0.07')).toBe(7);
    expect(rupeesToMinor('19.99')).toBe(1999);
  });
  it('rejects zero, negatives, empty, extra decimals and text', () => {
    for (const bad of ['', '0', '0.00', '-5', '1.234', 'abc', '1e3', '5.']) expect(rupeesToMinor(bad)).toBeNull();
  });
  it('round-trips minor units to the input text', () => {
    expect(minorToRupeesInput(500000)).toBe('5000');
    expect(minorToRupeesInput(150050)).toBe('1500.50');
    expect(rupeesToMinor(minorToRupeesInput(1999))).toBe(1999);
  });
});

describe('catalog class states', () => {
  const state = (key: string) => featureUiState(catalog.features.find((f) => f.key === key)!).state;
  it('maps every class to the contract state', () => {
    expect(state('orders')).toBe('locked-on');
    expect(state('menu')).toBe('locked-on');
    expect(state('ai_bot')).toBe('toggle');
    expect(state('reports')).toBe('not-selectable-yet');
    expect(state('custom_domain')).toBe('per-restaurant');
    expect(state('multi_branch')).toBe('unavailable');
  });
});

describe('dependency validation', () => {
  it('reports missing dependencies and treats always-included ones as present', () => {
    expect(validateDependencies(catalog, ['knowledge_faqs'])).toEqual([{ feature: 'knowledge_faqs', requires: ['ai_bot'] }]);
    expect(validateDependencies(catalog, ['meta_cloud_api', 'catalog_sync', 'ai_bot', 'knowledge_faqs'])).toEqual([]);
    expect(validateDependencies(catalog, ['catalog_sync'])[0].requires).toEqual(['meta_cloud_api']);
  });
  it('turning a feature on also turns on the dependencies it needs (transitively) and says which', () => {
    const result = toggleFeature(catalog, [], 'knowledge_faqs', true);
    expect(result.ok).toBe(true);
    if (result.ok) {
      expect([...result.selected].sort()).toEqual(['ai_bot', 'catalog_sync', 'knowledge_faqs', 'meta_cloud_api']);
      expect([...result.added].sort()).toEqual(['ai_bot', 'catalog_sync', 'meta_cloud_api']);
    }
  });
  it('blocks turning a feature off while another selected feature needs it', () => {
    const result = toggleFeature(catalog, ['meta_cloud_api', 'catalog_sync', 'ai_bot'], 'catalog_sync', false);
    expect(result).toMatchObject({ ok: false });
    if (!result.ok) expect(result.reason).toContain('WhatsApp AI assistant');
  });
  it('refuses features that cannot be chosen', () => {
    expect(toggleFeature(catalog, [], 'custom_domain', true).ok).toBe(false);
    expect(toggleFeature(catalog, [], 'reports', true).ok).toBe(false);
  });
  it('refuses a feature whose dependency cannot be chosen', () => {
    const blocked: PlanCatalog = { ...catalog, features: [...catalog.features, { key: 'x', label: 'X', class: 'configurable', depends_on: ['custom_domain'], plan_selectable: true, always_included: false }] };
    const result = toggleFeature(blocked, [], 'x', true);
    expect(result.ok).toBe(false);
  });
});

describe('limits', () => {
  it('parses only selectable limits and range-checks them', () => {
    expect(parseLimits(catalog, { ai_daily_runs: '500', internal_cap: '3' })).toEqual({ limits: { ai_daily_runs: 500 }, errors: {} });
    expect(parseLimits(catalog, { ai_daily_runs: '0' }).errors.ai_daily_runs).toMatch(/from 1 to/);
    expect(parseLimits(catalog, { ai_daily_runs: '1.5' }).errors.ai_daily_runs).toMatch(/whole number/);
    expect(parseLimits(catalog, { ai_daily_runs: '' })).toEqual({ limits: {}, errors: {} });
  });
});

describe('version diff', () => {
  const [, growth] = plansFixture();
  const from = growth.current_version as unknown as PlanVersion;
  const to = growth.draft_version as unknown as PlanVersion;
  it('describes price, features and limits readably with catalog labels', () => {
    const lines = describeDiff(diffVersions(from, to, catalog));
    expect(lines).toContain('Price: Rs. 5,000 to Rs. 5,500 per month');
    expect(lines).toContain('Features added: Knowledge and FAQs');
    expect(lines).toContain('AI assistant replies per day: 500 to 800');
  });
  it('reports removed features and an empty diff', () => {
    expect(diffVersions(to, from, catalog).featuresRemoved).toEqual(['Knowledge and FAQs']);
    expect(diffVersions(from, from, catalog).empty).toBe(true);
  });
});

describe('error mapping', () => {
  it('turns the dependency error (error.code / error.details) into readable lines', () => {
    const body = dependencyErrorFixture().error;
    const info = mapPlanError(new ApiError(body.message, 422, body.code, body.details), catalog);
    expect(info.message).toMatch(/need other features/);
    expect(info.items).toEqual(['Knowledge and FAQs needs WhatsApp AI assistant.']);
  });
  it('maps conflict and rollout codes, and never leaks unknown server text', () => {
    expect(mapPlanError(new ApiError('x', 409, 'PLAN_PUBLICATION_DISABLED')).message).toMatch(/switched off/);
    expect(mapPlanError(new ApiError('x', 409, 'PLAN_VERSION_NOT_DRAFT')).message).toMatch(/no longer open/);
    expect(mapPlanError(new ApiError('x', 409, 'PLAN_ALREADY_PUBLISHED')).message).toMatch(/Archive/);
    expect(mapPlanError(new ApiError('SQLSTATE secret', 500, undefined)).message).not.toMatch(/SQLSTATE/);
    expect(mapPlanError(new ApiError('bad', 422, 'VALIDATION_ERROR', { slug: ['The slug has already been taken.'] })).items).toEqual(['The slug has already been taken.']);
  });
  it('treats a missing publication flag as off', () => {
    expect(publicationEnabled(catalog)).toBe(true);
    expect(publicationEnabled(catalogFixture(false) as unknown as PlanCatalog)).toBe(false);
    expect(publicationEnabled(undefined)).toBe(false);
  });
});
