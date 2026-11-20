import { Link, useSearchParams } from 'react-router-dom';
import { FinancePayments } from './FinancePayments';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { LegacyWeeklyBills } from './LegacyWeeklyBills';

const VIEWS = [{ id: 'payments', label: 'Payments' }, { id: 'bills', label: 'Weekly bills' }] as const;
type View = (typeof VIEWS)[number]['id'];

/**
 * Legacy weekly billing: the statements and payment claims of restaurants that are billed weekly instead of from a wallet. Kept in full
 * (nothing is removed while an obligation may be outstanding), but separate from the pay-as-you-go destinations.
 */
export function FinanceLegacy() {
  const [params, setParams] = useSearchParams();
  const view: View = params.get('view') === 'bills' ? 'bills' : 'payments';
  const choose = (next: View) => {
    const out = new URLSearchParams(params);
    out.set('view', next);
    // A restaurant filter only belongs to the payment queue.
    if (next === 'bills') out.delete('business_id');
    setParams(out, { replace: true });
  };

  return (
    <div className="space-y-4" data-testid="finance-legacy">
      <FinanceSectionHeader
        title="Legacy weekly billing"
        purpose="Weekly statements and the payments restaurants submit against them."
        actions={<Link to="/admin/finance?section=restaurants&model=legacy" className="text-sm font-medium text-emerald-700 hover:underline" data-testid="legacy-restaurants-link">View weekly-billed restaurants</Link>}
      />
      <p className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-2.5 text-sm text-slate-700" role="note" data-testid="legacy-banner">
        These restaurants are billed weekly, not from a wallet. Legacy statements and payments stay available while any obligation is outstanding. Wallet top-ups are reviewed under{' '}
        <Link to="/admin/finance?section=wallets" className="font-medium text-emerald-700 hover:underline">Wallets &amp; Top-ups</Link>.
      </p>
      <div role="group" aria-label="Legacy billing view" className="inline-flex rounded-lg border border-slate-200 p-0.5">
        {VIEWS.map((v) => (
          <button key={v.id} type="button" aria-pressed={view === v.id} onClick={() => choose(v.id)} data-testid={`legacy-view-${v.id}`}
            className={`rounded-md px-3 py-1.5 text-sm font-medium ${view === v.id ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}>{v.label}</button>
        ))}
      </div>
      {view === 'payments' ? <FinancePayments /> : <LegacyWeeklyBills />}
    </div>
  );
}
