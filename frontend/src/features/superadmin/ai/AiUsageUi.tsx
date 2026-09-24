import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import { AlertCircle, CheckCircle2, Clock3, Info, XCircle } from 'lucide-react';
import { cn } from '../../../lib/utils';

export function AiSectionHeading({ icon: Icon, title, description, action }: { icon: LucideIcon; title: string; description?: string; action?: ReactNode }) {
  return <div className="flex flex-col gap-3 border-b border-brand-border/60 pb-3 sm:flex-row sm:items-start sm:justify-between"><div className="flex items-start gap-3"><div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-emerald-200/70 bg-emerald-50 text-brand-primary"><Icon className="h-4 w-4" /></div><div><h2 className="text-base font-bold text-brand-navy">{title}</h2>{description && <p className="mt-0.5 text-xs text-brand-muted">{description}</p>}</div></div>{action}</div>;
}

export function AiStatusBadge({ status }: { status: string }) {
  const normalized = status.toLowerCase();
  const style = normalized.includes('healthy') || normalized === 'active' || normalized === 'paid' || normalized === 'generated' ? 'bg-emerald-50 text-emerald-700 border-emerald-200/80' : normalized.includes('over') || normalized.includes('error') || normalized.includes('failed') || normalized.includes('overdue') ? 'bg-rose-50 text-rose-700 border-rose-200/80' : normalized.includes('warning') || normalized.includes('alert') || normalized.includes('pending') ? 'bg-amber-50 text-amber-700 border-amber-200/80' : 'bg-slate-100 text-slate-600 border-slate-200';
  const Icon = style.includes('rose') ? XCircle : style.includes('amber') ? AlertCircle : style.includes('emerald') ? CheckCircle2 : Info;
  return <span className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[10px] font-semibold', style)}><Icon className="h-3 w-3" />{status}</span>;
}

export function MockUsageChart({ values, metric }: { values: readonly number[]; metric: string }) {
  return <div className="rounded-xl border border-brand-border/80 bg-brand-bg/40 p-4"><div className="mb-3 flex items-center justify-between text-[11px] text-brand-muted"><span>Mar 1</span><span>{metric} · Last 30 days</span><span>Mar 30</span></div><div className="flex h-40 items-end gap-1 sm:gap-1.5">{values.map((value, index) => <div key={index} className="group flex h-full flex-1 items-end"><div className="relative w-full rounded-t-sm bg-emerald-300 transition-colors group-hover:bg-brand-primary" style={{ height: `${Math.min(100, (value / Math.max(...values)) * 100)}%` }}><span className="absolute -top-5 left-1/2 hidden -translate-x-1/2 rounded bg-brand-navy px-1.5 py-0.5 text-[9px] text-white group-hover:block">{value}</span></div></div>)}</div><div className="mt-2 flex items-center justify-center gap-1.5 text-[10px] text-brand-muted"><Clock3 className="h-3 w-3" /> Historical chart data is unavailable for this view.</div></div>;
}
