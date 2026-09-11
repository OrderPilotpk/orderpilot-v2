import { LucideIcon } from 'lucide-react';
import { Card } from '../ui/card';
import { cn } from '../../lib/utils';

interface KPIStatCardProps {
  title: string;
  value: string | number;
  change?: string;
  changeType?: 'positive' | 'negative' | 'neutral';
  subtitle?: string;
  icon: LucideIcon;
  iconColor?: string;
  className?: string;
}

export function KPIStatCard({
  title,
  value,
  change,
  changeType = 'neutral',
  subtitle,
  icon: Icon,
  iconColor = 'text-brand-primary',
  className,
}: KPIStatCardProps) {
  return (
    <Card className={cn('p-5 hover:border-brand-border-dark transition-all duration-150', className)}>
      <div className="flex items-center justify-between">
        <span className="text-xs font-semibold uppercase tracking-wider text-brand-muted">
          {title}
        </span>
        <div className={cn('p-2 rounded-lg bg-brand-bg border border-brand-border/60', iconColor)}>
          <Icon className="w-5 h-5" />
        </div>
      </div>
      <div className="mt-3">
        <h3 className="text-2xl font-bold tracking-tight text-brand-navy">
          {value}
        </h3>
        {(change || subtitle) && (
          <div className="flex items-center gap-2 mt-1.5">
            {change && (
              <span
                className={cn(
                  'text-xs font-semibold px-2 py-0.5 rounded-full',
                  changeType === 'positive' && 'bg-status-success-bg text-status-success-text',
                  changeType === 'negative' && 'bg-status-danger-bg text-status-danger-text',
                  changeType === 'neutral' && 'bg-brand-bg text-brand-muted'
                )}
              >
                {change}
              </span>
            )}
            {subtitle && (
              <span className="text-xs text-brand-muted truncate">
                {subtitle}
              </span>
            )}
          </div>
        )}
      </div>
    </Card>
  );
}
