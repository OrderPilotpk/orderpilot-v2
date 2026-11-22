import * as React from 'react';
import { cva, type VariantProps } from 'class-variance-authority';
import { cn } from '../../lib/utils';

/**
 * A status label has four tones: neutral, success, warning, danger. Soft background, strong text, sentence case.
 * `default`, `info`, `secondary` and `outline` are deprecated aliases that resolve to the neutral tone, so old call sites keep working.
 */
const neutral = 'border border-line bg-counter text-ink';

const badgeVariants = cva(
  'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold transition-colors',
  {
    variants: {
      variant: {
        neutral,
        default: neutral,
        info: neutral,
        secondary: neutral,
        outline: 'border border-line-strong bg-paper text-ink',
        success: 'border border-success/20 bg-success-soft text-success',
        warning: 'border border-warning/20 bg-warning-soft text-warning',
        danger: 'border border-danger/20 bg-danger-soft text-danger',
      },
    },
    defaultVariants: {
      variant: 'neutral',
    },
  }
);

export interface BadgeProps
  extends React.HTMLAttributes<HTMLDivElement>,
    VariantProps<typeof badgeVariants> {}

function Badge({ className, variant, ...props }: BadgeProps) {
  return (
    <div className={cn(badgeVariants({ variant }), className)} {...props} />
  );
}

export { Badge, badgeVariants };
