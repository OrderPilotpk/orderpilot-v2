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
  iconColor = 'text-[#16A34A]',
  className,
}: KPIStatCardProps) {
  return (
    <Card className={cn('p-4 sm:p-5 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] hover:border-slate-300 transition-all duration-150', className)}>
      <div className="flex items-center justify-between">
        <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
          {title}
        </span>
        <div className={cn('w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-emerald-50 border border-emerald-200/60 flex items-center justify-center shrink-0', iconColor)}>
          <Icon className="w-4.5 h-4.5 sm:w-5 sm:h-5 stroke-[2]" />
        </div>
      </div>
      <div className="mt-2.5">
        <h3 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
          {value}
        </h3>
        {(change || subtitle) && (
          <div className="flex items-center gap-2 mt-1.5 flex-wrap">
            {change && (
              <span
                className={cn(
                  'text-[11px] font-bold px-2 py-0.5 rounded-md',
                  changeType === 'positive' && 'bg-emerald-50 text-emerald-700 border border-emerald-200/50',
                  changeType === 'negative' && 'bg-rose-50 text-rose-700 border border-rose-200/50',
                  changeType === 'neutral' && 'bg-slate-100 text-slate-600 border border-slate-200/50'
                )}
              >
                {change}
              </span>
            )}
            {subtitle && (
              <span className="text-xs text-slate-500 truncate">
                {subtitle}
              </span>
            )}
          </div>
        )}
      </div>
    </Card>
  );
}
