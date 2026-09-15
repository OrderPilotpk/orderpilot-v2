import React from 'react';
import { ChevronLeft, ChevronRight, Inbox } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface AdminDataTableProps {
  columns: { key: string; label: string; className?: string; align?: 'left' | 'center' | 'right' }[];
  children: React.ReactNode;
  isEmpty?: boolean;
  emptyMessage?: string;
  totalItems?: number;
  currentPage?: number;
  totalPages?: number;
  onPageChange?: (page: number) => void;
  className?: string;
}

export function AdminDataTable({
  columns,
  children,
  isEmpty = false,
  emptyMessage = 'No records found matching your filters.',
  totalItems,
  currentPage = 1,
  totalPages = 1,
  onPageChange,
  className,
}: AdminDataTableProps) {
  return (
    <div className={cn('bg-white rounded-xl border border-brand-border/80 shadow-xs overflow-hidden', className)}>
      <div className="overflow-x-auto">
        <table className="w-full text-left border-collapse">
          <thead>
            <tr className="bg-brand-bg/70 border-b border-brand-border/80 text-[11px] font-bold uppercase tracking-wider text-brand-muted">
              {columns.map((col) => (
                <th
                  key={col.key}
                  className={cn(
                    'px-4 py-3 font-bold',
                    col.align === 'center' && 'text-center',
                    col.align === 'right' && 'text-right',
                    col.className
                  )}
                >
                  {col.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-brand-border/60 text-xs text-brand-slate">
            {isEmpty ? (
              <tr>
                <td colSpan={columns.length} className="py-12 text-center">
                  <div className="flex flex-col items-center justify-center text-brand-muted space-y-2">
                    <Inbox className="w-8 h-8 text-brand-placeholder" />
                    <p className="text-xs font-medium">{emptyMessage}</p>
                  </div>
                </td>
              </tr>
            ) : (
              children
            )}
          </tbody>
        </table>
      </div>

      {/* Pagination Bar */}
      {totalPages > 1 && onPageChange && (
        <div className="px-4 py-3 bg-brand-bg/40 border-t border-brand-border/60 flex items-center justify-between text-xs text-brand-muted">
          <span>
            Page <strong className="text-brand-navy">{currentPage}</strong> of{' '}
            <strong className="text-brand-navy">{totalPages}</strong> ({totalItems || 0} total items)
          </span>
          <div className="flex items-center gap-1.5">
            <button
              onClick={() => onPageChange(Math.max(1, currentPage - 1))}
              disabled={currentPage <= 1}
              className="p-1.5 rounded-lg border border-brand-border bg-white disabled:opacity-40 disabled:cursor-not-allowed hover:bg-brand-bg transition-colors"
            >
              <ChevronLeft className="w-3.5 h-3.5" />
            </button>
            <button
              onClick={() => onPageChange(Math.min(totalPages, currentPage + 1))}
              disabled={currentPage >= totalPages}
              className="p-1.5 rounded-lg border border-brand-border bg-white disabled:opacity-40 disabled:cursor-not-allowed hover:bg-brand-bg transition-colors"
            >
              <ChevronRight className="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
