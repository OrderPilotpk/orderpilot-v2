import type { ReactNode } from 'react';

/** Heading of one Finance destination: a title, one plain sentence of purpose, and the destination's main action. Used by every destination. */
export function FinanceSectionHeader({ title, purpose, actions }: { title: string; purpose: string; actions?: ReactNode }) {
  return (
    <header className="flex flex-wrap items-start justify-between gap-3">
      <div className="min-w-0">
        <h2 className="text-xl font-bold text-slate-900">{title}</h2>
        <p className="mt-0.5 max-w-3xl text-sm text-slate-500">{purpose}</p>
      </div>
      {actions ? <div className="flex flex-wrap items-center gap-2">{actions}</div> : null}
    </header>
  );
}
