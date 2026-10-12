import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import { AlertCircle, CheckCircle2, Clock3, Info, XCircle } from 'lucide-react';
import { cn } from '../../../lib/utils';

export function AiSectionHeading({
  icon: Icon,
  title,
  description,
  action,
}: {
  icon: LucideIcon;
  title: string;
  description?: string;
  action?: ReactNode;
}) {
  return (
    <div className="flex flex-col gap-3 border-b border-slate-100 pb-4 sm:flex-row sm:items-start sm:justify-between">
      <div className="flex items-start gap-3">
        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-emerald-200/80 bg-emerald-50 text-[#16A34A]">
          <Icon className="h-4.5 w-4.5" />
        </div>
        <div>
          <h2 className="text-base font-bold text-slate-900">{title}</h2>
          {description && <p className="mt-0.5 text-xs text-slate-500">{description}</p>}
        </div>
      </div>
      {action && <div className="shrink-0">{action}</div>}
    </div>
  );
}

export function AiStatusBadge({ status }: { status?: string | null }) {
  if (!status) {
    return (
      <span className="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-[10px] font-semibold text-slate-500">
        <Info className="h-3 w-3" />
        Unknown
      </span>
    );
  }

  const normalized = status.toLowerCase();
  let style = 'bg-slate-100 text-slate-600 border-slate-200';
  let Icon = Info;

  if (
    normalized.includes('healthy') ||
    normalized === 'active' ||
    normalized === 'paid' ||
    normalized === 'valid' ||
    normalized === 'enabled' ||
    normalized === 'approved' ||
    normalized === 'success'
  ) {
    style = 'bg-emerald-50 text-emerald-700 border-emerald-200/80';
    Icon = CheckCircle2;
  } else if (
    normalized.includes('over') ||
    normalized.includes('error') ||
    normalized.includes('fail') ||
    normalized.includes('invalid') ||
    normalized === 'disabled'
  ) {
    style = 'bg-rose-50 text-rose-700 border-rose-200/80';
    Icon = XCircle;
  } else if (
    normalized.includes('warn') ||
    normalized.includes('alert') ||
    normalized.includes('pending') ||
    normalized === 'unverified' ||
    normalized === 'partial'
  ) {
    style = 'bg-amber-50 text-amber-700 border-amber-200/80';
    Icon = AlertCircle;
  } else if (normalized.includes('no_data') || normalized === 'paused') {
    style = 'bg-slate-100 text-slate-600 border-slate-200';
    Icon = Clock3;
  }

  return (
    <span className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[10px] font-semibold capitalize', style)}>
      <Icon className="h-3 w-3" />
      {status.replace(/_/g, ' ')}
    </span>
  );
}
