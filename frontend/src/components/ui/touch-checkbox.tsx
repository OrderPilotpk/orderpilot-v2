import * as React from 'react';
import { Check } from 'lucide-react';
import { cn } from '../../lib/utils';

export type TouchCheckboxProps = Omit<React.InputHTMLAttributes<HTMLInputElement>, 'type'>;

/**
 * A checkbox whose real input is a 44 x 44 px touch target (kept invisible) while the box people see stays 20 px.
 * Keyboard, screen readers and forms still talk to a normal checkbox input; the drawn box shows the checked,
 * focus and disabled states through the input's own state.
 */
const TouchCheckbox = React.forwardRef<HTMLInputElement, TouchCheckboxProps>(({ className, ...props }, ref) => (
  <span className={cn('relative inline-flex h-11 w-11 shrink-0 items-center justify-center', className)}>
    <input
      ref={ref}
      type="checkbox"
      {...props}
      className="peer absolute inset-0 m-0 h-11 min-h-11 w-11 min-w-11 cursor-pointer appearance-none rounded-lg border-0 bg-transparent opacity-0 disabled:cursor-not-allowed"
    />
    <span
      aria-hidden="true"
      className="pointer-events-none h-5 w-5 rounded border border-line-strong bg-paper transition-colors peer-checked:border-accent peer-checked:bg-accent peer-focus-visible:ring-2 peer-focus-visible:ring-accent peer-focus-visible:ring-offset-2 peer-disabled:opacity-50"
    />
    <Check
      aria-hidden="true"
      className="pointer-events-none absolute h-3.5 w-3.5 stroke-[3] text-white opacity-0 peer-checked:opacity-100"
    />
  </span>
));
TouchCheckbox.displayName = 'TouchCheckbox';

export { TouchCheckbox };
