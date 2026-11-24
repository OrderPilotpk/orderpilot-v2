import * as React from 'react';
import { Slot } from '@radix-ui/react-slot';
import { cva, type VariantProps } from 'class-variance-authority';
import { cn } from '../../lib/utils';

/**
 * One primary button style (accent), one quiet style (paper with a line), one for destructive actions, and ghost / link for the
 * rest. The same action looks the same everywhere: "Confirm" and "Save" are always `default`.
 * `navy` is a deprecated alias of `default` (it used to make the same action a second colour); `secondary` is an alias of `outline`.
 */
const buttonVariants = cva(
  'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-lg text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50',
  {
    variants: {
      variant: {
        default: 'bg-accent text-accent-on hover:bg-accent-strong',
        navy: 'bg-accent text-accent-on hover:bg-accent-strong',
        destructive: 'bg-danger text-white hover:bg-danger/90',
        outline: 'border border-line-strong bg-paper text-ink hover:bg-counter',
        secondary: 'border border-line-strong bg-paper text-ink hover:bg-counter',
        ghost: 'text-ink-muted hover:bg-counter hover:text-ink',
        link: 'text-accent underline-offset-4 hover:underline',
      },
      // 44px on phones (a finger), a little denser from 640px up.
      size: {
        default: 'h-11 px-4 sm:h-10',
        sm: 'h-11 px-3 sm:h-9',
        lg: 'h-12 px-6 text-base',
        icon: 'h-11 w-11 p-0 sm:h-10 sm:w-10',
      },
    },
    defaultVariants: {
      variant: 'default',
      size: 'default',
    },
  }
);

export interface ButtonProps
  extends React.ButtonHTMLAttributes<HTMLButtonElement>,
    VariantProps<typeof buttonVariants> {
  asChild?: boolean;
}

const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
  ({ className, variant, size, asChild = false, ...props }, ref) => {
    const Comp = asChild ? Slot : 'button';
    return (
      <Comp
        className={cn(buttonVariants({ variant, size, className }))}
        ref={ref}
        {...props}
      />
    );
  }
);
Button.displayName = 'Button';

export { Button, buttonVariants };
