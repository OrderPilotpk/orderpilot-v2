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
  iconColor = 'text-accent',
  className,
}: KPIStatCardProps) {
  return (
    <Card className={cn('p-4 sm:p-5 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-line-strong transition-all duration-150', className)}>
      <div className="flex items-center justify-between">
        <span className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">
          {title}
        </span>
        <div className={cn('w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-accent-soft border border-accent/30 flex items-center justify-center shrink-0', iconColor)}>
          <Icon className="w-[18px] h-[18px] sm:w-5 sm:h-5 stroke-[2]" />
        </div>
      </div>
      <div className="mt-2.5">
        <h3 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
          {value}
        </h3>
        {(change || subtitle) && (
          <div className="flex items-center gap-2 mt-1.5 flex-wrap">
            {change && (
              <span
                className={cn(
                  'text-[11px] font-bold px-2 py-0.5 rounded-md',
                  changeType === 'positive' && 'bg-accent-soft text-accent-strong border border-accent/30',
                  changeType === 'negative' && 'bg-danger-soft text-danger border border-danger/30',
                  changeType === 'neutral' && 'bg-counter text-ink-muted border border-line'
                )}
              >
                {change}
              </span>
            )}
            {subtitle && (
              <span className="text-xs text-ink-muted truncate">
                {subtitle}
              </span>
            )}
          </div>
        )}
      </div>
    </Card>
  );
}
