import { ApiError } from '../../../../api/http';
import type { CatalogFeature, CatalogLimit, PlanCatalog, PlanVersion } from './planTypes';

/* ---------- money ---------- */

/** Rupees typed by an administrator ("1500", "1,500.50") to integer minor units; null when it is not a positive amount with at most two decimals. */
export function rupeesToMinor(input: string): number | null {
  const clean = input.trim().replace(/,/g, '');
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(clean);
  if (!match) return null;
  const minor = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0') || '0');
  return Number.isSafeInteger(minor) && minor > 0 ? minor : null;
}

/** Minor units to the text shown in the rupees input ("500000" -> "5000", "50050" -> "500.50"). */
export function minorToRupeesInput(minor: number): string {
  const whole = Math.floor(minor / 100);
  const frac = minor % 100;
  return frac === 0 ? String(whole) : `${whole}.${String(frac).padStart(2, '0')}`;
}

/** "Rs. 5,000" (paisa only when not whole) – display only. */
export function formatPrice(minor: number): string {
  const whole = Math.floor(minor / 100);
  const frac = minor % 100;
  return `Rs. ${whole.toLocaleString('en-PK')}${frac ? `.${String(frac).padStart(2, '0')}` : ''}`;
}

/* ---------- catalog classification ---------- */

export type FeatureUiState = 'locked-on' | 'toggle' | 'not-selectable-yet' | 'per-restaurant' | 'unavailable' | 'not-offered';

export interface FeatureStateInfo {
  state: FeatureUiState;
  label: string;
  /** Why the feature cannot be chosen, in the catalog's words (null when it is a choice or simply always included). */
  reason: string | null;
  locked: boolean;
  included: boolean;
}

/** The editor state of a feature, driven only by the catalog (class, plan_selectable, advertised, unavailable_reason). */
export function featureUiState(feature: CatalogFeature): FeatureStateInfo {
  const reason = feature.unavailable_reason?.message ?? null;
  switch (feature.class) {
    case 'mandatory': return { state: 'locked-on', label: 'Always included', reason: null, locked: true, included: true };
    case 'included':
      // An included feature that must not be advertised (voice ordering) is shown as not offered, never as part of every plan.
      return feature.advertised === false
        ? { state: 'not-offered', label: 'Not offered yet', reason, locked: true, included: false }
        : { state: 'locked-on', label: 'Included', reason: null, locked: true, included: true };
    case 'configurable':
      return feature.plan_selectable
        ? { state: 'toggle', label: '', reason: null, locked: false, included: false }
        : { state: 'not-selectable-yet', label: 'Not available to choose yet', reason, locked: true, included: feature.always_included };
    case 'opt_in': return { state: 'per-restaurant', label: 'Set per restaurant by the platform team', reason, locked: true, included: false };
    default: return { state: 'unavailable', label: 'Not available yet', reason, locked: true, included: false };
  }
}

/** True when the feature can be chosen by the administrator (a toggle). */
export const isChoosable = (feature: CatalogFeature): boolean => featureUiState(feature).state === 'toggle';

/** Keys every plan carries and may name to customers (the preview lists exactly these plus the chosen advertised features). */
export function automaticKeys(catalog: PlanCatalog): string[] {
  return catalog.features.filter((f) => f.advertised !== false && (featureUiState(f).included || f.always_included)).map((f) => f.key);
}

/** Chosen features the preview may show: only real choices. A stored draft that names an unadvertised, unreleased or unknown key never shows it. */
export const advertisedKeys = (catalog: PlanCatalog, keys: readonly string[]): string[] =>
  keys.filter((k) => {
    const feature = catalog.features.find((f) => f.key === k);
    return !!feature && feature.advertised !== false && isChoosable(feature);
  });

/**
 * Why a choosable feature cannot be switched on right now because of its dependencies (a needed feature that is neither in the plan
 * nor a choice). Null when switching it on works (needed choosable features are switched on with it).
 */
export function dependencyBlocker(catalog: PlanCatalog, feature: CatalogFeature, selected: readonly string[]): string | null {
  if (!isChoosable(feature) || selected.includes(feature.key)) return null;
  const result = toggleFeature(catalog, selected, feature.key, true);
  return result.ok ? null : result.reason;
}

export type FeatureGroupId = 'always' | 'choose' | 'blocked';
export const GROUP_TITLES: Record<FeatureGroupId, string> = { always: 'Always included', choose: 'Choose features', blocked: 'Cannot be chosen (with the reason)' };

/** Three groups by what the administrator can do: nothing to decide, a real choice, or a feature that cannot be chosen (and why). */
export function groupFeatures(catalog: PlanCatalog): Array<{ cls: FeatureGroupId; title: string; features: CatalogFeature[] }> {
  const groupOf = (f: CatalogFeature): FeatureGroupId => {
    const state = featureUiState(f).state;
    return state === 'locked-on' ? 'always' : state === 'toggle' ? 'choose' : 'blocked';
  };
  const order: FeatureGroupId[] = ['always', 'choose', 'blocked'];
  return order.map((cls) => ({ cls, title: GROUP_TITLES[cls], features: catalog.features.filter((f) => groupOf(f) === cls) })).filter((g) => g.features.length > 0);
}

export const selectableLimits = (catalog: PlanCatalog): CatalogLimit[] => catalog.limits.filter((l) => l.selectable);

export const featureLabel = (catalog: PlanCatalog | undefined, key: string): string => catalog?.features.find((f) => f.key === key)?.label ?? key;
export const limitLabel = (catalog: PlanCatalog | undefined, key: string): string => catalog?.limits.find((l) => l.key === key)?.label ?? key;

/* ---------- dependency validation ---------- */

export interface DependencyIssue { feature: string; requires: string[] }

/** A dependency is satisfied when it is selected or the plan carries it anyway (locked-on / always included). */
function isPresent(catalog: PlanCatalog, selected: ReadonlySet<string>, key: string): boolean {
  if (selected.has(key)) return true;
  const feature = catalog.features.find((f) => f.key === key);
  return !!feature && (featureUiState(feature).included || feature.always_included);
}

/** Selected features whose `depends_on` are missing (the server checks the same at publish). */
export function validateDependencies(catalog: PlanCatalog, selected: Iterable<string>): DependencyIssue[] {
  const set = new Set(selected);
  const issues: DependencyIssue[] = [];
  for (const key of set) {
    const feature = catalog.features.find((f) => f.key === key);
    if (!feature) continue;
    const requires = feature.depends_on.filter((dep) => !isPresent(catalog, set, dep));
    if (requires.length) issues.push({ feature: key, requires });
  }
  return issues;
}

export type ToggleResult =
  | { ok: true; selected: string[]; added: string[] }
  | { ok: false; reason: string };

/**
 * Switch one feature on or off. Switching on also switches on the dependencies the administrator can choose (transitively) and reports
 * them; if a dependency cannot be chosen the change is refused with the reason. Switching off is refused while a selected feature needs it.
 */
export function toggleFeature(catalog: PlanCatalog, selected: readonly string[], key: string, on: boolean): ToggleResult {
  const feature = catalog.features.find((f) => f.key === key);
  if (!feature || !isChoosable(feature)) return { ok: false, reason: `${featureLabel(catalog, key)} cannot be chosen for a plan.` };
  const set = new Set(selected);
  if (!on) {
    const dependents = [...set].filter((k) => catalog.features.find((f) => f.key === k)?.depends_on.includes(key));
    if (dependents.length) {
      return { ok: false, reason: `${featureLabel(catalog, key)} is needed by ${dependents.map((k) => featureLabel(catalog, k)).join(', ')}. Turn ${dependents.length > 1 ? 'those' : 'that'} off first.` };
    }
    set.delete(key);
    return { ok: true, selected: [...set], added: [] };
  }
  const added: string[] = [];
  const visit = (k: string, trail: string[]): string | null => {
    if (set.has(k) || trail.includes(k)) return null;
    const f = catalog.features.find((x) => x.key === k);
    if (!f) return `${featureLabel(catalog, k)} is not in the catalog.`;
    for (const dep of f.depends_on) {
      if (isPresent(catalog, set, dep)) continue;
      const depFeature = catalog.features.find((x) => x.key === dep);
      if (!depFeature || !isChoosable(depFeature)) return `${featureLabel(catalog, k)} needs ${featureLabel(catalog, dep)}, which cannot be chosen for a plan.`;
      const problem = visit(dep, [...trail, k]);
      if (problem) return problem;
    }
    set.add(k);
    if (k !== key) added.push(k);
    return null;
  };
  const problem = visit(key, []);
  if (problem) return { ok: false, reason: problem };
  return { ok: true, selected: [...set], added };
}

export const dependencyMessage = (catalog: PlanCatalog, issue: DependencyIssue): string =>
  `${featureLabel(catalog, issue.feature)} needs ${issue.requires.map((r) => featureLabel(catalog, r)).join(', ')}.`;

/* ---------- limits ---------- */

/** Parse the limit inputs; invalid entries are reported by key. Empty means "no limit set". */
export function parseLimits(catalog: PlanCatalog, raw: Record<string, string>): { limits: Record<string, number>; errors: Record<string, string> } {
  const limits: Record<string, number> = {};
  const errors: Record<string, string> = {};
  for (const limit of selectableLimits(catalog)) {
    const text = (raw[limit.key] ?? '').trim();
    if (text === '') continue;
    const value = Number(text);
    if (!/^\d+$/.test(text) || !Number.isSafeInteger(value)) errors[limit.key] = 'Enter a whole number.';
    else if (value < limit.min || value > limit.max) errors[limit.key] = `Enter a number from ${limit.min.toLocaleString('en-PK')} to ${limit.max.toLocaleString('en-PK')}.`;
    else limits[limit.key] = value;
  }
  return { limits, errors };
}

/* ---------- version diff ---------- */

export interface VersionDiff {
  name: { from: string; to: string } | null;
  description: { from: string; to: string } | null;
  price: { from: number; to: number } | null;
  featuresAdded: string[];
  featuresRemoved: string[];
  limits: Array<{ key: string; label: string; from: number | null; to: number | null }>;
  empty: boolean;
}

/** What changed from `from` to `to` (labels from the catalog; an unknown key shows as itself). `from` null = the first version. */
export function diffVersions(from: PlanVersion | null, to: PlanVersion, catalog?: PlanCatalog): VersionDiff {
  const a = new Set(from?.features ?? []);
  const b = new Set(to.features);
  const limitKeys = [...new Set([...Object.keys(from?.limits ?? {}), ...Object.keys(to.limits)])].sort();
  const limits = limitKeys
    .map((key) => ({ key, label: limitLabel(catalog, key), from: from?.limits[key] ?? null, to: to.limits[key] ?? null }))
    .filter((l) => l.from !== l.to);
  const diff: VersionDiff = {
    name: from && from.name !== to.name ? { from: from.name, to: to.name } : null,
    description: from && (from.description ?? '') !== (to.description ?? '') ? { from: from.description ?? '', to: to.description ?? '' } : null,
    price: from && from.price_minor !== to.price_minor ? { from: from.price_minor, to: to.price_minor } : null,
    featuresAdded: [...b].filter((k) => !a.has(k)).map((k) => featureLabel(catalog, k)),
    featuresRemoved: [...a].filter((k) => !b.has(k)).map((k) => featureLabel(catalog, k)),
    limits,
    empty: false,
  };
  diff.empty = !diff.name && !diff.description && !diff.price && !diff.featuresAdded.length && !diff.featuresRemoved.length && !diff.limits.length;
  return diff;
}

/** Readable lines for a diff ("Price: Rs. 4,000 to Rs. 5,000 per month"). */
export function describeDiff(diff: VersionDiff): string[] {
  const lines: string[] = [];
  if (diff.name) lines.push(`Name: "${diff.name.from}" to "${diff.name.to}"`);
  if (diff.price) lines.push(`Price: ${formatPrice(diff.price.from)} to ${formatPrice(diff.price.to)} per month`);
  if (diff.description) lines.push('Description changed');
  if (diff.featuresAdded.length) lines.push(`Features added: ${diff.featuresAdded.join(', ')}`);
  if (diff.featuresRemoved.length) lines.push(`Features removed: ${diff.featuresRemoved.join(', ')}`);
  for (const l of diff.limits) lines.push(`${l.label}: ${l.from === null ? 'not set' : l.from.toLocaleString('en-PK')} to ${l.to === null ? 'not set' : l.to.toLocaleString('en-PK')}`);
  return lines;
}

/* ---------- error mapping ---------- */

export interface PlanErrorInfo { message: string; items: string[] }

const asKeys = (value: unknown): string[] => {
  if (Array.isArray(value)) {
    return value.map((v) => (typeof v === 'string' ? v : v && typeof v === 'object' && 'key' in v ? String((v as { key: unknown }).key) : '')).filter(Boolean);
  }
  if (value && typeof value === 'object') return Object.keys(value);
  return [];
};

/** Readable wording for the Plan Builder error codes (envelope `error.code` / `error.details`); raw server text is not shown for known codes. */
export function mapPlanError(error: unknown, catalog?: PlanCatalog): PlanErrorInfo {
  if (!(error instanceof ApiError)) return { message: 'The change could not be saved. Nothing was changed; check your connection and try again.', items: [] };
  const details = (error.details && typeof error.details === 'object' ? error.details : {}) as Record<string, unknown>;
  switch (error.code) {
    case 'PLAN_PRICE_INVALID': return { message: 'The monthly price must be a positive amount in rupees (up to two decimals).', items: [] };
    case 'PLAN_NAME_REQUIRED': return { message: 'Enter the name customers will see before publishing.', items: [] };
    case 'PLAN_FEATURE_NOT_SELECTABLE':
      return {
        message: 'Some selected features cannot be part of a plan.',
        items: asKeys(details.features).map((k) => `${featureLabel(catalog, k)} is unknown, unavailable, set per restaurant, or not released for plans yet.`),
      };
    case 'PLAN_FEATURE_DEPENDENCY_MISSING': {
      const missing = Array.isArray(details.missing) ? (details.missing as Array<{ feature?: string; requires?: string[] }>) : [];
      return {
        message: 'Some features need other features that are not in this plan.',
        items: missing.map((m) => `${featureLabel(catalog, String(m.feature ?? ''))} needs ${(m.requires ?? []).map((r) => featureLabel(catalog, r)).join(', ')}.`),
      };
    }
    case 'PLAN_LIMIT_INVALID':
      return { message: 'A limit is not allowed or is out of range.', items: asKeys(details.limits).map((k) => `${limitLabel(catalog, k)} is not a selectable limit or its value is out of range.`) };
    case 'PLAN_VERSION_NOT_DRAFT': return { message: 'This draft is no longer open, possibly because someone else just published it. The list has been refreshed.', items: [] };
    case 'PLAN_PUBLICATION_DISABLED': return { message: PUBLICATION_OFF_MESSAGE, items: [] };
    case 'PLAN_ARCHIVED': return { message: 'This plan is archived. Restore it first.', items: [] };
    case 'PLAN_ALREADY_PUBLISHED': return { message: 'This plan has been published before, so it cannot be deleted. Archive it instead.', items: [] };
    default:
      if (error.status === 404) return { message: 'This plan no longer exists. The list has been refreshed.', items: [] };
      if (error.status === 403) return { message: 'You are not allowed to change plans.', items: [] };
      if (error.status === 429) return { message: 'Too many attempts. Wait a moment and try again.', items: [] };
      if (error.status === 422) {
        // Laravel request validation: { message, errors: { field: [..] } } (ApiClient keeps errors as details).
        const items = Object.values(details).flatMap((v) => (Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string') : []));
        return { message: 'Some entries need attention.', items };
      }
      return { message: 'The change could not be saved. Nothing was changed; try again.', items: [] };
  }
}

/** Publishing is allowed only when the catalog says so (rollout control); a missing flag is treated as off (fail closed). */
export const publicationEnabled = (catalog: PlanCatalog | undefined): boolean => catalog?.publication_enabled === true;
export const PUBLICATION_OFF_MESSAGE = 'Publishing is switched off on this server. Drafts can still be created and edited.';

export const isKebabSlug = (slug: string): boolean => /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug);
