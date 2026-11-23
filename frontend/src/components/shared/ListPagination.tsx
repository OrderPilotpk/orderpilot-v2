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
    'inline-flex min-h-11 items-center gap-1 rounded-lg border border-line bg-paper px-3 text-sm font-semibold text-ink transition-colors hover:bg-counter disabled:cursor-not-allowed disabled:opacity-40 sm:min-h-9';

  return (
    <nav
      aria-label="Pagination"
      className="flex flex-col justify-between gap-3 border-t border-line bg-counter px-4 py-3 text-sm text-ink-muted sm:flex-row sm:items-center sm:px-6"
    >
      <span>
        Showing <strong className="tabular-nums text-ink">{from}–{to}</strong> of <strong className="tabular-nums text-ink">{total}</strong>
      </span>
      <div className="flex items-center gap-1.5 flex-wrap">
        <button type="button" className={button} disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
          <ChevronLeft className="w-3.5 h-3.5" />
          Previous
        </button>
        {pageNumbers(page, lastPage).map((n, i) =>
          n === 'gap' ? (
            <span key={`gap-${i}`} className="px-1 text-ink-subtle">…</span>
          ) : (
            <button
              key={n}
              type="button"
              aria-label={`Page ${n}`}
              aria-current={n === page ? 'page' : undefined}
              onClick={() => onPageChange(n)}
              className={
                n === page
                  ? 'inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg bg-ink px-2 text-sm font-semibold tabular-nums text-paper sm:min-h-9 sm:min-w-9'
                  : 'inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-line bg-paper px-2 text-sm font-semibold tabular-nums text-ink hover:bg-counter sm:min-h-9 sm:min-w-9'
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
