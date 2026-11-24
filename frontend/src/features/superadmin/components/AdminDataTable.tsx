import React from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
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

/**
 * Give every cell of a row the label of its column, so that on a phone, where the table stacks into one block per row,
 * each value is read with its name. A cell that already has a data-label keeps it.
 */
function labelRows(children: React.ReactNode, columns: AdminDataTableProps['columns']): React.ReactNode {
  return React.Children.map(children, (row) => {
    if (!React.isValidElement(row) || row.type !== 'tr') return row;
    let index = 0;
    const cells = React.Children.map((row.props as { children?: React.ReactNode }).children, (cell) => {
      if (!React.isValidElement(cell)) return cell;
      const label = columns[index++]?.label;
      const props = cell.props as Record<string, unknown>;
      return React.cloneElement(cell as React.ReactElement<Record<string, unknown>>, { 'data-label': props['data-label'] ?? label });
    });
    return React.cloneElement(row, undefined, cells);
  });
}

/**
 * A plain ruled table for the SuperAdmin. On desktop it is a dense table; under 768px each row becomes a stacked block
 * with every value labelled by its column (no sideways scrolling), and the pager buttons are 44px.
 */
export function AdminDataTable({
  columns,
  children,
  isEmpty = false,
  emptyMessage = 'No records match these filters.',
  totalItems,
  currentPage = 1,
  totalPages = 1,
  onPageChange,
  className,
}: AdminDataTableProps) {
  return (
    <div className={cn('overflow-hidden rounded-xl border border-line bg-paper', className)}>
      <div className="md:overflow-x-auto">
        <table className="w-full border-collapse text-left max-md:block">
          <thead className="max-md:sr-only">
            <tr className="border-b border-line bg-counter text-xs font-semibold text-ink-muted">
              {columns.map((col) => (
                <th
                  key={col.key}
                  scope="col"
                  className={cn('px-4 py-3', col.align === 'center' && 'text-center', col.align === 'right' && 'text-right', col.className)}
                >
                  {col.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody
            className={cn(
              'divide-y divide-line text-sm text-ink md:text-[13px]',
              'max-md:block max-md:[&>tr]:block max-md:[&>tr]:space-y-1.5 max-md:[&>tr]:px-4 max-md:[&>tr]:py-3',
              'max-md:[&>tr>td]:grid max-md:[&>tr>td]:grid-cols-[minmax(6rem,auto)_1fr] max-md:[&>tr>td]:items-start max-md:[&>tr>td]:gap-x-3 max-md:[&>tr>td>*]:col-start-2 max-md:[&>tr>td>*]:justify-self-end',
              'max-md:[&>tr>td]:p-0 max-md:[&>tr>td]:text-right max-md:[&>tr>td]:text-sm',
              'max-md:[&>tr>td]:before:shrink-0 max-md:[&>tr>td]:before:text-left max-md:[&>tr>td]:before:text-xs max-md:[&>tr>td]:before:font-medium max-md:[&>tr>td]:before:text-ink-muted max-md:[&>tr>td]:before:content-[attr(data-label)]',
            )}
          >
            {isEmpty ? (
              <tr>
                <td colSpan={columns.length} className="px-4 py-12 text-center text-sm text-ink-muted max-md:before:content-none">
                  {emptyMessage}
                </td>
              </tr>
            ) : (
              labelRows(children, columns)
            )}
          </tbody>
        </table>
      </div>

      {totalPages > 1 && onPageChange && (
        <div className="flex items-center justify-between gap-3 border-t border-line px-4 py-3 text-sm text-ink-muted">
          <span>
            Page <strong className="font-semibold text-ink">{currentPage}</strong> of <strong className="font-semibold text-ink">{totalPages}</strong>
            {typeof totalItems === 'number' && <> · {totalItems} in total</>}
          </span>
          <div className="flex items-center gap-1.5">
            <button
              type="button"
              aria-label="Previous page"
              onClick={() => onPageChange(Math.max(1, currentPage - 1))}
              disabled={currentPage <= 1}
              className="flex h-11 w-11 items-center justify-center rounded-lg border border-line-strong bg-paper hover:bg-counter disabled:cursor-not-allowed disabled:opacity-40 sm:h-9 sm:w-9"
            >
              <ChevronLeft className="h-4 w-4" />
            </button>
            <button
              type="button"
              aria-label="Next page"
              onClick={() => onPageChange(Math.min(totalPages, currentPage + 1))}
              disabled={currentPage >= totalPages}
              className="flex h-11 w-11 items-center justify-center rounded-lg border border-line-strong bg-paper hover:bg-counter disabled:cursor-not-allowed disabled:opacity-40 sm:h-9 sm:w-9"
            >
              <ChevronRight className="h-4 w-4" />
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
