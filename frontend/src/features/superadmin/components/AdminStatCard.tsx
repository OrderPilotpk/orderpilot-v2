import React from 'react';
import { LucideIcon } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface AdminStatCardProps {
  title: string;
  value: string | number;
  subtitle?: string;
  breakdown?: React.ReactNode;
  icon?: LucideIcon;
  iconColor?: string;
  onClick?: () => void;
  className?: string;
}

export function AdminStatCard({
  title,
  value,
  subtitle,
  breakdown,
  icon: Icon,
  iconColor = 'text-brand-primary',
  onClick,
  className,
}: AdminStatCardProps) {
  return (
    <div
      onClick={onClick}
      className={cn(
        'bg-white rounded-xl border border-brand-border/80 p-5 shadow-xs transition-all duration-200',
        onClick && 'cursor-pointer hover:border-brand-primary/40 hover:shadow-md',
        className
      )}
    >
      <div className="flex items-start justify-between">
        <span className="text-xs font-semibold text-brand-muted uppercase tracking-wider">{title}</span>
        {Icon && (
          <div className={cn('p-2 rounded-lg bg-brand-bg border border-brand-border/60', iconColor)}>
            <Icon className="w-4 h-4" />
          </div>
        )}
      </div>

      <div className="mt-3">
        <div className="text-2xl font-bold tracking-tight text-brand-navy">{value}</div>
        {subtitle && <p className="text-xs text-brand-muted mt-1 font-medium">{subtitle}</p>}
        {breakdown && <div className="mt-2.5 pt-2.5 border-t border-brand-border/50 text-xs text-brand-muted">{breakdown}</div>}
      </div>
    </div>
  );
}
