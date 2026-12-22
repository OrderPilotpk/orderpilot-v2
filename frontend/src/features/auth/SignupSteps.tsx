import { cn } from '../../lib/utils';

export interface SignupStepInfo {
  title: string;
  /** One word under its part of the progress bar. */
  short: string;
}

/**
 * Where the owner is: "Step 2 of 3" in words, and a bar in three parts with a short name under each (the current one in the accent).
 * A finished step can be opened again from its part; a later one only through Continue, so every step is checked in order.
 */
export function SignupProgress({
  steps,
  current,
  furthest,
  onOpen,
}: {
  steps: SignupStepInfo[];
  current: number;
  furthest: number;
  onOpen: (step: number) => void;
}) {
  return (
    <nav aria-label="Sign-up steps" className="mx-auto mt-3 w-full max-w-md" data-testid="signup-progress">
      <p className="text-sm text-ink-muted" data-testid="signup-step-count">
        Step {current} of {steps.length}<span className="sr-only">: {steps[current - 1].title}</span>
      </p>
      <ol className="mt-3 flex gap-2">
        {steps.map((s, i) => {
          const n = i + 1;
          const active = n === current;
          const reachable = n <= furthest && !active;
          const done = n < current || reachable;
          return (
            <li key={s.title} className="flex-1">
              <button
                type="button"
                onClick={() => reachable && onOpen(n)}
                disabled={!reachable}
                aria-current={active ? 'step' : undefined}
                aria-label={`Step ${n}: ${s.title}${active ? ' (current step)' : done ? ' (done)' : ''}`}
                className={cn(
                  'group flex w-full flex-col gap-1.5 rounded-md pb-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2',
                  reachable ? 'cursor-pointer' : 'cursor-default',
                )}
              >
                <span
                  className={cn(
                    'block h-1.5 w-full rounded-full transition-colors motion-reduce:transition-none',
                    active ? 'bg-accent' : done ? 'bg-accent/50 group-hover:bg-accent' : 'bg-line',
                  )}
                  aria-hidden="true"
                />
                <span
                  className={cn('text-xs', active ? 'font-semibold text-accent-strong' : done ? 'text-ink-muted group-hover:text-ink' : 'text-ink-subtle')}
                  aria-hidden="true"
                >
                  {s.short}
                </span>
              </button>
            </li>
          );
        })}
      </ol>
    </nav>
  );
}
