import { cn } from '../../lib/utils';

export interface SignupStepInfo {
  title: string;
  /** One short line under the heading: why this step is asked. */
  hint: string;
}

/**
 * Where the owner is: "Step 2 of 3: Your restaurant" in words, and a row of pills (the current one long). A finished step can be
 * opened again by its pill; a later one only through Continue, so every step is checked in order.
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
    <nav aria-label="Sign-up steps" className="mt-2 flex flex-col items-center" data-testid="signup-progress">
      <p className="text-base text-ink-muted" data-testid="signup-step-count">
        Step {current} of {steps.length}: <span className="font-medium text-ink">{steps[current - 1].title}</span>
      </p>
      <ol className="mt-4 flex items-center gap-2">
        {steps.map((s, i) => {
          const n = i + 1;
          const active = n === current;
          const reachable = n <= furthest && !active;
          const done = n < current || reachable;
          return (
            <li key={s.title}>
              <button
                type="button"
                onClick={() => reachable && onOpen(n)}
                disabled={!reachable}
                aria-current={active ? 'step' : undefined}
                aria-label={`Step ${n}: ${s.title}${active ? ' (current step)' : done ? ' (done)' : ''}`}
                className={cn(
                  'flex h-6 items-center rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2',
                  reachable ? 'cursor-pointer' : 'cursor-default',
                )}
              >
                <span
                  className={cn(
                    'block h-2 rounded-full transition-all duration-200 motion-reduce:transition-none',
                    active ? 'w-9 bg-accent' : done ? 'w-2.5 bg-accent/60 hover:bg-accent' : 'w-2.5 bg-line-strong/60',
                  )}
                  aria-hidden="true"
                />
              </button>
            </li>
          );
        })}
      </ol>
    </nav>
  );
}
