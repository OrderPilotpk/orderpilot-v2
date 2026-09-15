import { Utensils, Scissors, Stethoscope, ShoppingBag, Briefcase, Layers } from 'lucide-react';
import { BusinessType } from '../mock/mockAdminData';
import { cn } from '../../../lib/utils';

interface BusinessTypeBadgeProps {
  type: BusinessType;
  showIcon?: boolean;
  className?: string;
}

const typeConfigs: Record<BusinessType, { label: string; icon: any; colorClass: string }> = {
  restaurant: {
    label: 'Restaurant',
    icon: Utensils,
    colorClass: 'bg-orange-50 text-orange-700 border-orange-200/80',
  },
  salon: {
    label: 'Salon',
    icon: Scissors,
    colorClass: 'bg-pink-50 text-pink-700 border-pink-200/80',
  },
  clinic: {
    label: 'Clinic',
    icon: Stethoscope,
    colorClass: 'bg-teal-50 text-teal-700 border-teal-200/80',
  },
  ecommerce: {
    label: 'Ecommerce',
    icon: ShoppingBag,
    colorClass: 'bg-blue-50 text-blue-700 border-blue-200/80',
  },
  agency: {
    label: 'Agency',
    icon: Briefcase,
    colorClass: 'bg-purple-50 text-purple-700 border-purple-200/80',
  },
  other: {
    label: 'Other',
    icon: Layers,
    colorClass: 'bg-gray-50 text-gray-700 border-gray-200/80',
  },
};

export function BusinessTypeBadge({ type, showIcon = true, className }: BusinessTypeBadgeProps) {
  const config = typeConfigs[type] || typeConfigs.other;
  const Icon = config.icon;

  return (
    <span
      className={cn(
        'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-md text-xs font-semibold border tracking-tight shrink-0',
        config.colorClass,
        className
      )}
    >
      {showIcon && <Icon className="w-3.5 h-3.5" />}
      {config.label}
    </span>
  );
}
