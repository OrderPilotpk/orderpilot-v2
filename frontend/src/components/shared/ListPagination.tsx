import { ChevronLeft, ChevronRight } from 'lucide-react';

interface ListPaginationProps {
  page: number;
  pageSize: number;
  total: number;
  onPageChange: (page: number) => void;
}

/** Page numbers to show: the first, the last and the neighbours of the current page, with "…" for the gaps. */
export function pageNumbers(current: number, last: number): (number | 'gap')[] {
  const wanted = new Set([1, last, current - 1, current, current + 1].filter((n) => n >= 1 && n <= last));
  const sorted = [...wanted].sort((a, b) => a - b);
  const out: (number | 'gap')[] = [];
  sorted.forEach((n, i) => {
    if (i > 0 && n - sorted[i - 1] > 1) out.push('gap');
    out.push(n);
  });
  return out;
}

/** "Showing 11–20 of 154" with Previous, page numbers and Next. Shows nothing when everything fits on one page. */
export function ListPagination({ page, pageSize, total, onPageChange }: ListPaginationProps) {
  const lastPage = Math.max(1, Math.ceil(total / pageSize));
  if (total <= pageSize) return null;

  const from = (page - 1) * pageSize + 1;
  const to = Math.min(total, page * pageSize);
  const button =
    'inline-flex items-center gap-1 px-3 py-1.5 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed shadow-xs transition-colors';

  return (
    <nav
      aria-label="Pagination"
      className="px-4 sm:px-6 py-3.5 border-t border-slate-100 bg-slate-50/50 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-slate-500"
    >
      <span>
        Showing <strong className="text-slate-900">{from}–{to}</strong> of <strong className="text-slate-900">{total}</strong>
      </span>
      <div className="flex items-center gap-1.5 flex-wrap">
        <button type="button" className={button} disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
          <ChevronLeft className="w-3.5 h-3.5" />
          Previous
        </button>
        {pageNumbers(page, lastPage).map((n, i) =>
          n === 'gap' ? (
            <span key={`gap-${i}`} className="px-1 text-slate-400">…</span>
          ) : (
            <button
              key={n}
              type="button"
              aria-label={`Page ${n}`}
              aria-current={n === page ? 'page' : undefined}
              onClick={() => onPageChange(n)}
              className={
                n === page
                  ? 'min-w-8 px-2 py-1.5 rounded-xl bg-slate-900 text-white font-semibold'
                  : 'min-w-8 px-2 py-1.5 rounded-xl border border-slate-200 bg-white text-slate-700 font-semibold hover:bg-slate-50'
              }
            >
              {n}
            </button>
          )
        )}
        <button type="button" className={button} disabled={page >= lastPage} onClick={() => onPageChange(page + 1)}>
          Next
          <ChevronRight className="w-3.5 h-3.5" />
        </button>
      </div>
    </nav>
  );
}
