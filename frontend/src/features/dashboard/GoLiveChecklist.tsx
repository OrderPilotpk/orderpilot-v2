import { Check } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';
import type { GoLiveSummary } from './goLive';

/** The get-live card: how far set up is, the one next step with its button, and the other steps as a short ruled list. */
export function GoLiveChecklist({ summary, onHide }: { summary: GoLiveSummary; onHide: () => void }) {
  const { steps, done, total, next } = summary;

  return (
    <section className="rounded-xl border border-line bg-paper p-4 sm:p-5" aria-label="Get your restaurant live" data-testid="go-live">
      <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h2 className="text-lg font-semibold text-ink">Get your restaurant live</h2>
        <p className="text-sm font-medium text-ink-muted" data-testid="go-live-count">{done} of {total} done</p>
      </div>

      <div
        role="progressbar"
        aria-label="Set up progress"
        aria-valuemin={0}
        aria-valuemax={total}
        aria-valuenow={done}
        aria-valuetext={`${done} of ${total} steps done`}
        className="mt-3 flex gap-1.5"
      >
        {steps.map((step) => <span key={step.id} className={cn('h-1.5 flex-1 rounded-full', step.done ? 'bg-accent' : 'bg-line')} aria-hidden="true" />)}
      </div>

      {next && (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-3" data-testid="go-live-next">
          <div className="min-w-0">
            <p className="font-semibold text-ink">Next: {next.title}</p>
            <p className="text-sm text-ink-muted">{next.detail}</p>
          </div>
          <Button asChild className="shrink-0"><Link to={next.to}>{next.cta}</Link></Button>
        </div>
      )}

      <ol className="mt-4 divide-y divide-line border-t border-line">
        {steps.map((step) => (
          <li key={step.id} className="flex min-h-11 items-center gap-3 py-2 text-sm" data-testid={`go-live-step-${step.id}`} data-done={step.done}>
            <span className={cn('flex h-5 w-5 shrink-0 items-center justify-center rounded-full border', step.done ? 'border-accent bg-accent text-white' : 'border-line-strong text-transparent')} aria-hidden="true">
              <Check className="h-3 w-3" />
            </span>
            <span className={cn('flex-1', step.done ? 'text-ink-muted line-through' : 'font-medium text-ink')}>{step.title}</span>
            <span className="sr-only">{step.done ? 'Done' : 'Not done yet'}</span>
          </li>
        ))}
      </ol>

      <button type="button" onClick={onHide} className="mt-2 inline-flex min-h-11 items-center text-sm font-medium text-ink-muted underline-offset-4 hover:text-ink hover:underline">
        Hide this checklist
      </button>
    </section>
  );
}
