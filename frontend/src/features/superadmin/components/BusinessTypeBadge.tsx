import { Utensils, Scissors, Stethoscope, ShoppingBag, Briefcase, Layers } from 'lucide-react';
import { BusinessType } from '../mock/mockAdminData';
import { cn } from '../../../lib/utils';

interface BusinessTypeBadgeProps {
  type: BusinessType;
  showIcon?: boolean;
  className?: string;
}

const typeConfigs: Record<BusinessType, { label: string; icon: any }> = {
  restaurant: { label: 'Restaurant', icon: Utensils },
  salon: { label: 'Salon', icon: Scissors },
  clinic: { label: 'Clinic', icon: Stethoscope },
  ecommerce: { label: 'Ecommerce', icon: ShoppingBag },
  agency: { label: 'Agency', icon: Briefcase },
  other: { label: 'Other', icon: Layers },
};

/** The kind of business. It is a fact, not a status, so it is plain text with a small icon, never a coloured pill. */
export function BusinessTypeBadge({ type, showIcon = true, className }: BusinessTypeBadgeProps) {
  const config = typeConfigs[type] || typeConfigs.other;
  const Icon = config.icon;

  return (
    <span className={cn('inline-flex shrink-0 items-center gap-1.5 text-sm text-ink-muted', className)}>
      {showIcon && <Icon className="h-4 w-4 text-ink-subtle" aria-hidden="true" />}
      {config.label}
    </span>
  );
}
