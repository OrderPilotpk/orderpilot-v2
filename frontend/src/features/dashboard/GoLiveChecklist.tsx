import { Check } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';
import type { GoLiveSummary } from './goLive';

/** The get-live card: how far set up is, the one next step with its button, and the other steps as a short ruled list. */
export function GoLiveChecklist({ summary, onHide }: { summary: GoLiveSummary; onHide: () => void }) {
  const { steps, done, total, next } = summary;

  return (
    <section className="rounded-xl border border-line bg-paper p-3.5 sm:p-4" aria-label="Get your restaurant live" data-testid="go-live">
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
        <h2 className="text-base font-semibold text-ink sm:text-lg">Get your restaurant live</h2>
        <div className="flex items-center gap-3 text-sm">
          <p className="font-medium text-ink-muted tabular-nums" data-testid="go-live-count">{done} of {total} done</p>
          <button type="button" onClick={onHide} className="inline-flex min-h-11 items-center font-medium text-ink-muted underline-offset-4 hover:text-ink hover:underline sm:min-h-9">
            Hide this checklist
          </button>
        </div>
      </div>

      <div
        role="progressbar"
        aria-label="Set up progress"
        aria-valuemin={0}
        aria-valuemax={total}
        aria-valuenow={done}
        aria-valuetext={`${done} of ${total} steps done`}
        className="mt-2.5 flex gap-1.5"
      >
        {steps.map((step) => <span key={step.id} className={cn('h-1.5 flex-1 rounded-full', step.done ? 'bg-accent' : 'bg-line')} aria-hidden="true" />)}
      </div>

      {next && (
        <div className="mt-3 flex flex-wrap items-center justify-between gap-3" data-testid="go-live-next">
          <div className="min-w-0">
            <p className="font-semibold text-ink">Next: {next.title}</p>
            <p className="text-sm text-ink-muted">{next.detail}</p>
          </div>
          <Button asChild size="sm" className="shrink-0"><Link to={next.to}>{next.cta}</Link></Button>
        </div>
      )}

      <ol className="mt-3 grid grid-cols-1 gap-x-6 divide-y divide-line border-t border-line pt-1 sm:grid-cols-2 sm:divide-y-0">
        {steps.map((step) => (
          <li key={step.id} className="flex min-h-10 items-center gap-2.5 py-1.5 text-sm" data-testid={`go-live-step-${step.id}`} data-done={step.done}>
            <span className={cn('flex h-5 w-5 shrink-0 items-center justify-center rounded-full border', step.done ? 'border-accent bg-accent text-white' : 'border-line-strong text-transparent')} aria-hidden="true">
              <Check className="h-3 w-3" />
            </span>
            <span className={cn('flex-1', step.done ? 'text-ink-muted line-through' : 'font-medium text-ink')}>{step.title}</span>
            <span className="sr-only">{step.done ? 'Done' : 'Not done yet'}</span>
          </li>
        ))}
      </ol>
    </section>
  );
}
