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
    <div className="flex flex-col gap-3 border-b border-line pb-4 sm:flex-row sm:items-start sm:justify-between">
      <div className="flex items-start gap-3">
        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-accent/30 bg-accent-soft text-accent">
          <Icon className="h-[18px] w-[18px]" />
        </div>
        <div>
          <h2 className="text-base font-bold text-ink">{title}</h2>
          {description && <p className="mt-0.5 text-xs text-ink-muted">{description}</p>}
        </div>
      </div>
      {action && <div className="shrink-0">{action}</div>}
    </div>
  );
}

export function AiStatusBadge({ status }: { status?: string | null }) {
  if (!status) {
    return (
      <span className="inline-flex items-center gap-1.5 rounded-full border border-line bg-counter px-2.5 py-0.5 text-xs font-semibold text-ink-muted">
        <Info className="h-3 w-3" />
        Unknown
      </span>
    );
  }

  const normalized = status.toLowerCase();
  let style = 'bg-counter text-ink-muted border-line';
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
    style = 'bg-accent-soft text-accent-strong border-accent/30';
    Icon = CheckCircle2;
  } else if (
    normalized.includes('over') ||
    normalized.includes('error') ||
    normalized.includes('fail') ||
    normalized.includes('invalid') ||
    normalized === 'disabled'
  ) {
    style = 'bg-danger-soft text-danger border-danger/30';
    Icon = XCircle;
  } else if (
    normalized.includes('warn') ||
    normalized.includes('alert') ||
    normalized.includes('pending') ||
    normalized === 'unverified' ||
    normalized === 'partial'
  ) {
    style = 'bg-warning-soft text-warning border-warning/30';
    Icon = AlertCircle;
  } else if (normalized.includes('no_data') || normalized === 'paused') {
    style = 'bg-counter text-ink-muted border-line';
    Icon = Clock3;
  }

  return (
    <span className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold capitalize', style)}>
      <Icon className="h-3 w-3" />
      {status.replace(/_/g, ' ')}
    </span>
  );
}
