/**
 * FIXTURES ONLY. Synthetic, contract-conforming payloads (docs/billing/PLAN_BUILDER_API.md) used by the Plan Builder unit tests and by
 * the screenshot capture (plan-builder-screenshots.spec.ts). They are NOT real plans, prices or features and are never shipped in the app bundle.
 */
const base = { subscribers: null };

export const catalogFixture = (publicationEnabled = true) => ({
  currency: 'PKR', interval: 'month', publication_enabled: publicationEnabled,
  features: [
    { key: 'orders', label: 'Order management', description: 'Take and track orders.', class: 'mandatory', depends_on: [], plan_selectable: false, always_included: true, implemented: true },
    { key: 'menu', label: 'Menu management', description: 'Manage the menu.', class: 'included', depends_on: [], plan_selectable: false, always_included: true, implemented: true },
    { key: 'meta_cloud_api', label: 'WhatsApp connection', description: 'Connect a WhatsApp number.', class: 'configurable', depends_on: [], plan_selectable: true, always_included: false, implemented: true },
    { key: 'catalog_sync', label: 'Catalog sync', description: 'Sync the menu to WhatsApp.', class: 'configurable', depends_on: ['meta_cloud_api'], plan_selectable: true, always_included: false, implemented: true },
    { key: 'ai_bot', label: 'WhatsApp AI assistant', description: 'Answers customers automatically.', class: 'configurable', depends_on: ['meta_cloud_api', 'catalog_sync'], plan_selectable: true, always_included: false, implemented: true },
    { key: 'knowledge_faqs', label: 'Knowledge and FAQs', description: 'Teach the assistant.', class: 'configurable', depends_on: ['ai_bot'], plan_selectable: true, always_included: false, implemented: true },
    { key: 'reports', label: 'Advanced reports', description: 'Not released for plans yet.', class: 'configurable', depends_on: [], plan_selectable: false, always_included: true, implemented: true },
    { key: 'custom_domain', label: 'Custom domain', description: 'Set by the platform team per restaurant.', class: 'opt_in', depends_on: [], plan_selectable: false, always_included: false, implemented: true },
    { key: 'multi_branch', label: 'Multiple branches', description: 'Not built yet.', class: 'unavailable', depends_on: [], plan_selectable: false, always_included: false, implemented: false },
  ],
  limits: [
    { key: 'ai_daily_runs', label: 'AI assistant replies per day', description: 'Per restaurant.', unit: 'runs per day', min: 1, max: 100000, selectable: true },
    { key: 'internal_cap', label: 'Internal cap', description: null, unit: 'items', min: 1, max: 10, selectable: false },
  ],
});

const version = (over: Record<string, unknown>) => ({
  id: 'v', version: 1, name: 'Sample', description: null, price_minor: 100000, currency: 'PKR', interval: 'month', features: [], limits: {}, status: 'published',
  published_at: '2026-12-01T09:00:00Z', change_reason: 'Initial', subscribers: null, ...over,
});

export const plansFixture = () => [
  { id: 'p1', slug: 'starter-sample', internal_name: 'Sample starter', status: 'published', visibility: 'public', display_order: 1, is_recommended: false, ...base, updated_at: '2026-12-02T10:00:00Z',
    current_version: version({ id: 'p1v1', version: 1, name: 'Sample Starter', description: 'A sample entry plan.', price_minor: 150000, features: ['meta_cloud_api'], limits: {} }), draft_version: null },
  { id: 'p2', slug: 'growth-sample', internal_name: 'Sample growth', status: 'published', visibility: 'public', display_order: 2, is_recommended: true, ...base, updated_at: '2026-12-05T10:00:00Z',
    current_version: version({ id: 'p2v2', version: 2, name: 'Sample Growth', description: 'A sample mid plan.', price_minor: 500000, features: ['meta_cloud_api', 'catalog_sync', 'ai_bot'], limits: { ai_daily_runs: 500 }, change_reason: 'Added the assistant' }),
    draft_version: version({ id: 'p2v3', version: 3, name: 'Sample Growth', description: 'A sample mid plan.', price_minor: 550000, features: ['meta_cloud_api', 'catalog_sync', 'ai_bot', 'knowledge_faqs'], limits: { ai_daily_runs: 800 }, status: 'draft', published_at: null, change_reason: 'Price and FAQs' }) },
  { id: 'p3', slug: 'next-sample', internal_name: 'Sample next', status: 'draft', visibility: 'private', display_order: 3, is_recommended: false, ...base, updated_at: '2026-12-06T10:00:00Z',
    current_version: null, draft_version: version({ id: 'p3v1', version: 1, name: 'Sample Next', description: null, price_minor: 900000, features: ['meta_cloud_api'], limits: {}, status: 'draft', published_at: null, change_reason: 'Draft' }) },
  { id: 'p4', slug: 'legacy-sample', internal_name: 'Sample retired', status: 'archived', visibility: 'private', display_order: 9, is_recommended: false, ...base, updated_at: '2026-11-20T10:00:00Z',
    current_version: version({ id: 'p4v1', version: 1, name: 'Sample Retired', price_minor: 80000, features: [], limits: {} }), draft_version: null },
];

export const planDetailFixture = (id = 'p2') => {
  const plan = plansFixture().find((p) => p.id === id)!;
  const versions: unknown[] = [plan.draft_version, plan.current_version].filter(Boolean);
  if (id === 'p2') versions.push(version({ id: 'p2v1', version: 1, name: 'Sample Growth', description: 'A sample mid plan.', price_minor: 400000, features: ['meta_cloud_api', 'catalog_sync'], limits: {}, status: 'superseded', change_reason: 'Launch' }));
  return { ...plan, versions };
};

export const dependencyErrorFixture = () => ({
  error: { code: 'PLAN_FEATURE_DEPENDENCY_MISSING', message: 'Missing dependencies.', request_id: 'req-fixture', details: { missing: [{ feature: 'knowledge_faqs', requires: ['ai_bot'] }] } },
});
