import { useSearchParams } from 'react-router-dom';
import { PaygHealth, type PaygTarget } from './PaygHealth';
import { PaygIncidents } from './PaygIncidents';
import { PaygPricingFeatures } from './PaygPricingFeatures';
import { PaygRestaurants } from './PaygRestaurants';

const VIEWS = [
  { value: 'health', label: 'Health' }, { value: 'restaurants', label: 'Restaurants' },
  { value: 'incidents', label: 'Incidents' }, { value: 'pricing', label: 'Pricing & Features' },
] as const;
type View = (typeof VIEWS)[number]['value'];

/** Phase 9 — the PAYG section of Finance: one place for the pay-as-you-go cohort. Extends the existing Finance page; replaces nothing. */
export function PaygControl() {
  const [params, setParams] = useSearchParams();
  const raw = params.get('payg') as View | null;
  const view: View = VIEWS.some((v) => v.value === raw) ? (raw as View) : 'health';

  const go = (next: View, extra: Record<string, string> = {}) => {
    const out = new URLSearchParams({ section: 'payg' });
    if (next !== 'health') out.set('payg', next);
    for (const [k, v] of Object.entries(extra)) out.set(k, v);
    setParams(out);
  };
  const open = (target: PaygTarget) => {
    if (target.tab === 'restaurants') go('restaurants', target.cohort === 'all' ? {} : { pcohort: target.cohort });
    else go(target.tab);
  };

  return (
    <div className="space-y-4" data-testid="payg-control">
      <nav aria-label="Pay-as-you-go views" className="flex flex-wrap gap-1 border-b border-slate-200 pb-2">
        {VIEWS.map((v) => (
          <button key={v.value} type="button" aria-current={view === v.value ? 'page' : undefined} onClick={() => go(v.value)}
            className={`rounded-md px-3 py-1.5 text-sm font-medium ${view === v.value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}>{v.label}</button>
        ))}
      </nav>
      {view === 'health' && <PaygHealth onOpen={open} />}
      {view === 'restaurants' && <PaygRestaurants />}
      {view === 'incidents' && <PaygIncidents />}
      {view === 'pricing' && <PaygPricingFeatures />}
    </div>
  );
}
