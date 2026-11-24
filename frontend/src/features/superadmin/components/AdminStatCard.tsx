import React from 'react';
import { LucideIcon } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface AdminStatCardProps {
  title: string;
  value: string | number;
  subtitle?: string;
  breakdown?: React.ReactNode;
  /** Accepted for compatibility; figures are shown as plain numbers without an icon chip. */
  icon?: LucideIcon;
  /** Accepted for compatibility; not used. */
  iconColor?: string;
  onClick?: () => void;
  className?: string;
}

/**
 * One platform figure: a plain label, the number in tabular figures, one line of what it counts. Clickable figures are real buttons.
 * No icon chip, no all-capitals label, no hover lift.
 */
export function AdminStatCard({ title, value, subtitle, breakdown, onClick, className }: AdminStatCardProps) {
  const body = (
    <>
      <span className="block text-sm font-medium text-ink-muted">{title}</span>
      <span className="mt-1 block text-2xl font-semibold tabular-nums tracking-tight text-ink">{value}</span>
      {subtitle && <span className="mt-1 block text-xs text-ink-muted">{subtitle}</span>}
    </>
  );
  return (
    <div className={cn('rounded-xl border border-line bg-paper p-4', className)}>
      {onClick ? (
        <button type="button" onClick={onClick} className="block w-full rounded-lg text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent">
          {body}
        </button>
      ) : (
        body
      )}
      {breakdown && <div className="mt-3 border-t border-line pt-3 text-sm text-ink-muted">{breakdown}</div>}
    </div>
  );
}
