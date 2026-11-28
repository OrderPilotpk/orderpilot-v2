import * as React from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { cn } from '../../lib/utils';
import { Input, type InputProps } from './input';

/**
 * A password box with an eye button that shows or hides what is typed, so people can check it before saving.
 * Each box has its own button.
 */
const PasswordInput = React.forwardRef<HTMLInputElement, Omit<InputProps, 'type'>>(
  ({ className, ...props }, ref) => {
    const [visible, setVisible] = React.useState(false);
    const label = visible ? 'Hide password' : 'Show password';

    return (
      <div className="relative">
        <Input ref={ref} {...props} type={visible ? 'text' : 'password'} className={cn('pr-11', className)} />
        <button
          type="button"
          onClick={() => setVisible((current) => !current)}
          aria-label={label}
          aria-pressed={visible}
          title={label}
          className="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-lg text-ink-subtle transition-colors hover:text-ink focus-visible:outline-none focus-visible:text-accent"
        >
          {visible ? <EyeOff className="h-4 w-4" aria-hidden="true" /> : <Eye className="h-4 w-4" aria-hidden="true" />}
        </button>
      </div>
    );
  },
);
PasswordInput.displayName = 'PasswordInput';

export { PasswordInput };
