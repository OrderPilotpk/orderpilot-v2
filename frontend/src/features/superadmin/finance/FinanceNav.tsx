import { Link } from 'react-router-dom';
import { PRIMARY_DESTINATIONS, navSectionFor, type FinanceSection } from './financeRoutes';

/**
 * The only Finance navigation: seven destinations. Plain links, so the back
 * button, bookmarks and open-in-new-tab all work. There is nothing nested below these.
 */
export function FinanceNav({ active, badges = {} }: { active: FinanceSection; badges?: Partial<Record<FinanceSection, number>> }) {
  const current = navSectionFor(active);
  const item = (id: FinanceSection, label: string, hint: string) => {
    const on = current === id;
    const badge = badges[id];
    return (
      <Link
        key={id}
        to={id === 'overview' ? '/admin/finance' : `/admin/finance?section=${id}`}
        title={hint}
        aria-current={on ? 'page' : undefined}
        data-testid={`finance-nav-${id}`}
        className={`inline-flex min-h-11 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-2 text-sm sm:min-h-0 font-medium transition ${
          on ? 'bg-slate-900 text-white shadow-sm' : 'text-ink hover:bg-counter'
        }`}
      >
        {label}
        {badge ? <span className={`rounded-full px-1.5 text-xs font-semibold ${on ? 'bg-paper/20 text-white' : 'bg-warning-soft text-warning'}`}>{badge > 99 ? '99+' : badge}</span> : null}
      </Link>
    );
  };
  return (
    <nav aria-label="Finance" className="flex items-center gap-1 overflow-x-auto border-b border-line pb-2 md:flex-wrap md:overflow-visible" data-testid="finance-nav">
      <div className="flex items-center gap-1 md:flex-wrap">{PRIMARY_DESTINATIONS.map((d) => item(d.id, d.label, d.hint))}</div>
    </nav>
  );
}
