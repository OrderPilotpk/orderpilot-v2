import * as React from 'react';
import { cva, type VariantProps } from 'class-variance-authority';
import { cn } from '../../lib/utils';

const badgeVariants = cva(
  'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold transition-colors focus:outline-none focus:ring-2 focus:ring-offset-2',
  {
    variants: {
      variant: {
        default:
          'bg-brand-primary/10 text-brand-primary border border-brand-primary/20',
        success:
          'bg-status-success-bg text-status-success-text border border-status-success/20',
        warning:
          'bg-status-warning-bg text-status-warning-text border border-status-warning/20',
        danger:
          'bg-status-danger-bg text-status-danger-text border border-status-danger/20',
        info:
          'bg-status-info-bg text-status-info-text border border-status-info/20',
        secondary:
          'bg-brand-bg text-brand-slate border border-brand-border',
        outline:
          'text-brand-slate border border-brand-border bg-white',
      },
    },
    defaultVariants: {
      variant: 'default',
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
