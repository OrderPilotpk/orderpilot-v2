import { LucideIcon } from 'lucide-react';
import { Button } from '../ui/button';
import { cn } from '../../lib/utils';

interface EmptyStateProps {
  icon: LucideIcon;
  title: string;
  description: string;
  actionLabel?: string;
  onAction?: () => void;
  className?: string;
}

export function EmptyState({
  icon: Icon,
  title,
  description,
  actionLabel,
  onAction,
  className,
}: EmptyStateProps) {
  return (
    <div
      className={cn(
        'flex flex-col items-center justify-center p-8 text-center rounded-xl border border-dashed border-brand-border bg-white',
        className
      )}
    >
      <div className="p-3 rounded-full bg-brand-bg text-brand-muted mb-4 border border-brand-border/80">
        <Icon className="w-8 h-8 text-brand-muted" />
      </div>
      <h3 className="text-base font-semibold text-brand-navy mb-1">{title}</h3>
      <p className="text-sm text-brand-muted max-w-sm mb-5">{description}</p>
      {actionLabel && onAction && (
        <Button onClick={onAction} size="sm">
          {actionLabel}
        </Button>
      )}
    </div>
  );
}
