import React from 'react';
import { Search, X, Filter } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface FilterBarProps {
  searchQuery: string;
  onSearchChange: (q: string) => void;
  searchPlaceholder?: string;
  filters?: React.ReactNode;
  onClearFilters?: () => void;
  isFiltered?: boolean;
  className?: string;
}

export function FilterBar({
  searchQuery,
  onSearchChange,
  searchPlaceholder = 'Search...',
  filters,
  onClearFilters,
  isFiltered = false,
  className,
}: FilterBarProps) {
  return (
    <div className={cn('bg-white p-3.5 rounded-xl border border-brand-border/80 shadow-xs space-y-3', className)}>
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
        {/* Search Input */}
        <div className="relative flex-1 min-w-[240px]">
          <Search className="w-4 h-4 text-brand-muted absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
          <input
            type="text"
            value={searchQuery}
            onChange={(e) => onSearchChange(e.target.value)}
            placeholder={searchPlaceholder}
            className="w-full pl-9 pr-8 py-1.5 text-xs bg-brand-bg/50 border border-brand-border rounded-lg focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/20 focus:border-brand-primary text-brand-navy placeholder:text-brand-placeholder font-medium transition-all"
          />
          {searchQuery && (
            <button
              onClick={() => onSearchChange('')}
              className="absolute right-2.5 top-1/2 -translate-y-1/2 text-brand-muted hover:text-brand-navy p-0.5"
            >
              <X className="w-3.5 h-3.5" />
            </button>
          )}
        </div>

        {/* Clear Filters Button */}
        {isFiltered && onClearFilters && (
          <button
            onClick={onClearFilters}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-rose-600 bg-rose-50 hover:bg-rose-100 rounded-lg border border-rose-200 transition-colors shrink-0"
          >
            <X className="w-3.5 h-3.5" />
            Clear Filters
          </button>
        )}
      </div>

      {/* Filter Selectors Grid */}
      {filters && (
        <div className="pt-2 border-t border-brand-border/40 flex flex-wrap items-center gap-2.5">
          <div className="flex items-center gap-1 text-[11px] font-bold text-brand-muted uppercase tracking-wider mr-1">
            <Filter className="w-3 h-3 text-brand-primary" />
            Filters:
          </div>
          {filters}
        </div>
      )}
    </div>
  );
}
