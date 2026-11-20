import { Link } from 'react-router-dom';
import { LEGACY_DESTINATION, PRIMARY_DESTINATIONS, navSectionFor, type FinanceSection } from './financeRoutes';

/**
 * The only Finance navigation: seven destinations plus one clearly separate link to legacy weekly billing. Plain links, so the back
 * button, bookmarks and open-in-new-tab all work. There is nothing nested below these.
 */
export function FinanceNav({ active, badges = {} }: { active: FinanceSection; badges?: Partial<Record<FinanceSection, number>> }) {
  const current = navSectionFor(active);
  const item = (id: FinanceSection, label: string, hint: string, muted = false) => {
    const on = current === id;
    const badge = badges[id];
    return (
      <Link
        key={id}
        to={id === 'overview' ? '/admin/finance' : `/admin/finance?section=${id}`}
        title={hint}
        aria-current={on ? 'page' : undefined}
        data-testid={`finance-nav-${id}`}
        className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-2 text-sm font-medium transition ${
          on ? 'bg-slate-900 text-white shadow-sm' : muted ? 'text-slate-500 hover:bg-slate-100' : 'text-slate-700 hover:bg-slate-100'
        }`}
      >
        {label}
        {badge ? <span className={`rounded-full px-1.5 text-[11px] font-semibold ${on ? 'bg-white/20 text-white' : 'bg-amber-100 text-amber-800'}`}>{badge > 99 ? '99+' : badge}</span> : null}
      </Link>
    );
  };
  return (
    <nav aria-label="Finance" className="flex items-center gap-1 overflow-x-auto border-b border-slate-200 pb-2 md:flex-wrap md:overflow-visible" data-testid="finance-nav">
      <div className="flex items-center gap-1 md:flex-wrap">{PRIMARY_DESTINATIONS.map((d) => item(d.id, d.label, d.hint))}</div>
      <span className="mx-2 hidden h-5 w-px shrink-0 bg-slate-200 xl:block" aria-hidden="true" />
      {item(LEGACY_DESTINATION.id, LEGACY_DESTINATION.label, LEGACY_DESTINATION.hint, true)}
    </nav>
  );
}
