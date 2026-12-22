import { Check } from 'lucide-react';
import { cn } from '../../lib/utils';

export interface SignupStepInfo {
  title: string;
  /** One short line under the heading: why this step is asked. */
  hint: string;
}

/**
 * Where the owner is in the sign-up: "Step 2 of 4" in words for everyone, a numbered row of the four steps on wider screens and a
 * bar on phones. A finished step can be opened again; a later one only through Continue, so every step is checked in order.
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
  const percent = Math.round((current / steps.length) * 100);
  return (
    <nav aria-label="Sign-up steps" className="mb-6" data-testid="signup-progress">
      <p className="text-sm font-medium text-ink-muted" data-testid="signup-step-count">
        Step {current} of {steps.length}
        <span className="sm:hidden">: {steps[current - 1].title}</span>
      </p>
      <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-counter sm:hidden" aria-hidden="true">
        <div className="h-full rounded-full bg-accent transition-[width] duration-300 ease-out motion-reduce:transition-none" style={{ width: `${percent}%` }} />
      </div>
      <ol className="mt-3 hidden grid-cols-4 gap-2 sm:grid">
        {steps.map((s, i) => {
          const n = i + 1;
          const done = n < current || (n <= furthest && n !== current);
          const active = n === current;
          const reachable = n <= furthest && !active;
          return (
            <li key={s.title} className="min-w-0">
              <button
                type="button"
                onClick={() => reachable && onOpen(n)}
                disabled={!reachable}
                aria-current={active ? 'step' : undefined}
                className={cn(
                  'group flex w-full flex-col items-start gap-1.5 rounded-lg text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2',
                  reachable ? 'cursor-pointer' : 'cursor-default',
                )}
              >
                <span className={cn('h-1 w-full rounded-full transition-colors', active || done ? 'bg-accent' : 'bg-line')} aria-hidden="true" />
                <span className="flex min-w-0 items-center gap-1.5">
                  <span
                    className={cn(
                      'flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold tabular-nums',
                      active ? 'bg-accent text-white' : done ? 'bg-accent-soft text-accent-strong' : 'bg-counter text-ink-subtle',
                    )}
                    aria-hidden="true"
                  >
                    {done ? <Check className="h-3 w-3" /> : n}
                  </span>
                  <span className={cn('truncate text-xs font-medium', active ? 'text-ink' : done ? 'text-ink-muted group-hover:text-ink' : 'text-ink-subtle')}>
                    {s.title}
                    <span className="sr-only">{active ? ' (current step)' : done ? ' (done)' : ''}</span>
                  </span>
                </span>
              </button>
            </li>
          );
        })}
      </ol>
    </nav>
  );
}

/** A choice card with a native checkbox or radio inside: the whole card is the label, and focus shows on the card. */
export function ChoiceCard({
  type,
  name,
  id,
  checked,
  onChange,
  title,
  detail,
  testId,
}: {
  type: 'checkbox' | 'radio';
  name: string;
  id: string;
  checked: boolean;
  onChange: (checked: boolean) => void;
  title: string;
  detail?: string;
  testId?: string;
}) {
  return (
    <label
      htmlFor={id}
      data-testid={testId}
      className={cn(
        'flex min-h-[52px] cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition-colors focus-within:ring-2 focus-within:ring-accent hover:bg-counter/60',
        checked ? 'border-accent bg-accent-soft/40' : 'border-line bg-paper',
      )}
    >
      <input
        id={id}
        type={type}
        name={name}
        checked={checked}
        onChange={(e) => onChange(e.target.checked)}
        className="mt-0.5 h-5 w-5 shrink-0 rounded border-line-strong accent-accent"
      />
      <span className="min-w-0">
        <span className="block text-base font-medium text-ink">{title}</span>
        {detail && <span className="mt-0.5 block text-sm text-ink-muted">{detail}</span>}
      </span>
    </label>
  );
}
