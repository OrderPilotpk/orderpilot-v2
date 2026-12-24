import { Check } from 'lucide-react';
import { advertisedKeys, automaticKeys, featureLabel, formatPrice, limitLabel } from './planLogic';
import type { PlanCatalog } from './planTypes';

export interface PreviewInput {
  name: string;
  description: string;
  priceMinor: number | null;
  features: string[];
  limits: Record<string, number>;
  isRecommended: boolean;
}

/**
 * Pricing-card preview. Mirrors the public API item (name, price per month, description, features = chosen + always included with
 * labels, limits with value and unit, recommended flag). Everything shown is the form's real data and the catalog's labels.
 */
export function PlanPricingCard({ catalog, input }: { catalog: PlanCatalog; input: PreviewInput }) {
  const keys = [...new Set([...automaticKeys(catalog), ...advertisedKeys(catalog, input.features)])];
  // Catalog order, so the preview reads the same way regardless of the order of clicks.
  const ordered = catalog.features.filter((f) => keys.includes(f.key)).map((f) => f.key);
  const limits = Object.entries(input.limits).map(([key, value]) => ({ key, value, unit: catalog.limits.find((l) => l.key === key)?.unit ?? '' }));
  return (
    <article className="relative rounded-2xl border border-line bg-paper p-5 shadow-sm" aria-label="Pricing card preview" data-testid="plan-preview">
      {input.isRecommended && (
        <span className="absolute -top-3 left-5 rounded-full bg-accent px-3 py-0.5 text-xs font-semibold text-accent-on" data-testid="preview-ribbon">Recommended</span>
      )}
      <h3 className="text-lg font-bold text-ink" data-testid="preview-name">{input.name.trim() || <span className="text-ink-subtle">Plan name</span>}</h3>
      <p className="mt-2 flex items-baseline gap-1" data-testid="preview-price">
        {input.priceMinor ? (
          <>
            <span className="text-3xl font-bold text-ink">{formatPrice(input.priceMinor)}</span>
            <span className="text-sm text-ink-muted">per month</span>
          </>
        ) : <span className="text-sm text-ink-subtle">Price not set</span>}
      </p>
      {input.description.trim() && <p className="mt-2 text-sm text-ink-muted" data-testid="preview-description">{input.description.trim()}</p>}
      <h4 className="mt-4 text-xs font-semibold uppercase tracking-wider text-ink-muted">What is included</h4>
      <ul className="mt-2 space-y-1.5" data-testid="preview-features">
        {ordered.map((key) => (
          <li key={key} className="flex items-start gap-2 text-sm text-ink"><Check className="mt-0.5 h-4 w-4 shrink-0 text-accent-strong" aria-hidden="true" />{featureLabel(catalog, key)}</li>
        ))}
        {ordered.length === 0 && <li className="text-sm text-ink-subtle">No features yet</li>}
      </ul>
      {limits.length > 0 && (
        <>
          <h4 className="mt-4 text-xs font-semibold uppercase tracking-wider text-ink-muted">Limits</h4>
          <ul className="mt-2 space-y-1.5" data-testid="preview-limits">
            {limits.map((l) => (
              <li key={l.key} className="text-sm text-ink">{limitLabel(catalog, l.key)}: <span className="font-semibold">{l.value.toLocaleString('en-PK')}</span> {l.unit}</li>
            ))}
          </ul>
        </>
      )}
    </article>
  );
}
