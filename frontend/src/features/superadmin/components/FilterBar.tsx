import React, { useId, useState } from 'react';
import { Search, X, SlidersHorizontal } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface FilterBarProps {
  searchQuery: string;
  onSearchChange: (q: string) => void;
  searchPlaceholder?: string;
  filters?: React.ReactNode;
  onClearFilters?: () => void;
  isFiltered?: boolean;
  /** One line describing the filters in use, shown while the filter panel is closed (for example "Restaurant · Suspended"). */
  activeSummary?: string;
  className?: string;
}

/**
 * Search is always visible; the filters sit behind one "Filters" control. While they are closed, a one-line summary says which
 * filters are on and offers to clear them. The filter controls stay mounted when closed, so their state is never lost.
 */
export function FilterBar({
  searchQuery,
  onSearchChange,
  searchPlaceholder = 'Search…',
  filters,
  onClearFilters,
  isFiltered = false,
  activeSummary,
  className,
}: FilterBarProps) {
  const [open, setOpen] = useState(false);
  const panelId = useId();

  return (
    <div className={cn('space-y-3 rounded-xl border border-line bg-paper p-3', className)} data-testid="admin-filter-bar">
      <div className="flex flex-wrap items-center gap-2">
        <div className="relative min-w-0 flex-1 basis-60">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
          <input
            type="text"
            value={searchQuery}
            onChange={(e) => onSearchChange(e.target.value)}
            placeholder={searchPlaceholder}
            aria-label={searchPlaceholder.replace(/…|\.\.\.$/, '')}
            className="min-h-11 w-full rounded-lg border border-line-strong bg-paper pl-9 pr-10 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30 sm:min-h-10 sm:text-sm"
          />
          {searchQuery && (
            <button
              type="button"
              onClick={() => onSearchChange('')}
              aria-label="Clear search"
              className="absolute right-1 top-1/2 flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-md text-ink-subtle hover:bg-counter hover:text-ink"
            >
              <X className="h-4 w-4" />
            </button>
          )}
        </div>

        {filters && (
          <button
            type="button"
            onClick={() => setOpen((v) => !v)}
            aria-expanded={open}
            aria-controls={panelId}
            className={cn(
              'inline-flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm font-medium sm:min-h-10',
              isFiltered ? 'border-ink bg-ink text-white' : 'border-line-strong bg-paper text-ink hover:bg-counter',
            )}
          >
            <SlidersHorizontal className="h-4 w-4" aria-hidden="true" />
            Filters
          </button>
        )}
      </div>

      {!open && isFiltered && (
        <div className="flex flex-wrap items-center gap-2 text-sm" data-testid="admin-filter-summary">
          <span className="text-ink-muted">Showing:</span>
          <span className="font-medium text-ink">{activeSummary || 'Filtered results'}</span>
          {onClearFilters && (
            <button type="button" onClick={onClearFilters} className="min-h-11 px-1 font-medium text-accent hover:underline sm:min-h-0">
              Clear filters
            </button>
          )}
        </div>
      )}

      {filters && (
        <div id={panelId} hidden={!open} className="space-y-3 border-t border-line pt-3">
          <div className="flex flex-wrap items-center gap-2.5">{filters}</div>
          {isFiltered && onClearFilters && (
            <button type="button" onClick={onClearFilters} className="min-h-11 text-sm font-medium text-accent hover:underline sm:min-h-0">
              Clear filters
            </button>
          )}
        </div>
      )}
    </div>
  );
}
