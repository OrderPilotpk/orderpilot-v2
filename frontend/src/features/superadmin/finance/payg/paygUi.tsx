import type { ReactNode } from 'react';
import { AlertCircle, Loader2, RefreshCw } from 'lucide-react';
import { Button } from '../../../../components/ui/button';
import { TONE_CLASS, type Tone } from './paygDisplay';

/** Small shared pieces of the Phase 9 SuperAdmin PAYG screens (accessible by default: roles, names, no colour-only meaning). */
export function Pill({ tone, children, title, testId }: { tone: Tone; children: ReactNode; title?: string; testId?: string }) {
  return (
    <span title={title} data-testid={testId} className={`inline-flex items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-medium ${TONE_CLASS[tone]}`}>
      {children}
    </span>
  );
}

export function Stat({ label, value, hint, tone = 'neutral', testId, action }: { label: string; value: ReactNode; hint?: string; tone?: Tone; testId?: string; action?: ReactNode }) {
  const accent = tone === 'danger' ? 'border-rose-200 bg-rose-50/50' : tone === 'warn' ? 'border-amber-200 bg-amber-50/50' : 'border-slate-200 bg-white';
  return (
    <div className={`flex h-full flex-col rounded-xl border p-4 ${accent}`}>
      <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">{label}</div>
      <div className="mt-2 text-2xl font-bold text-slate-900" data-testid={testId}>{value}</div>
      {hint && <p className="mt-1 text-xs text-slate-500">{hint}</p>}
      {action && <div className="mt-auto pt-2">{action}</div>}
    </div>
  );
}

export function LoadingBlock({ label }: { label: string }) {
  return (
    <div className="flex items-center justify-center gap-2 p-8 text-sm text-slate-500" role="status" data-testid="loading">
      <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> {label}
    </div>
  );
}

export function ErrorBox({ message, onRetry }: { message: string; onRetry: () => void }) {
  return (
    <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-center text-sm text-rose-700" role="status" data-testid="error-box">
      <AlertCircle className="mx-auto mb-1 h-5 w-5" aria-hidden="true" />
      <p className="font-semibold">{message}</p>
      <Button variant="outline" size="sm" onClick={onRetry} className="mt-2"><RefreshCw className="mr-2 h-4 w-4" aria-hidden="true" /> Retry</Button>
    </div>
  );
}

export function Empty({ children, testId }: { children: ReactNode; testId?: string }) {
  return <p className="rounded-xl border border-dashed border-slate-200 p-6 text-center text-sm text-slate-500" data-testid={testId ?? 'empty'}>{children}</p>;
}

export function Pager({ meta, onPage, label }: { meta: { current_page: number; last_page: number; total: number }; onPage: (page: number) => void; label: string }) {
  if (meta.last_page <= 1) return null;
  return (
    <nav className="flex items-center justify-between pt-3 text-xs text-slate-600" aria-label={label}>
      <span>Page {meta.current_page} of {meta.last_page} · {meta.total} in total</span>
      <div className="flex gap-1">
        <Button type="button" size="sm" variant="outline" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)} className="h-7 text-xs">Previous</Button>
        <Button type="button" size="sm" variant="outline" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)} className="h-7 text-xs">Next</Button>
      </div>
    </nav>
  );
}

export function SectionCard({ title, description, children, testId, action }: { title: string; description?: string; children: ReactNode; testId?: string; action?: ReactNode }) {
  return (
    <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" data-testid={testId} aria-label={title}>
      <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 className="text-sm font-semibold text-slate-900">{title}</h3>
          {description && <p className="mt-0.5 text-xs text-slate-500">{description}</p>}
        </div>
        {action}
      </div>
      {children}
    </section>
  );
}
