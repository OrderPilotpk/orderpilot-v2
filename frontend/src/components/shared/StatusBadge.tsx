import { Badge } from '../ui/badge';
import { OrderStatus } from '../../types';

interface StatusBadgeProps {
  status: OrderStatus | string;
  className?: string;
}

export function StatusBadge({ status, className }: StatusBadgeProps) {
  switch (status.toLowerCase()) {
    case 'new':
      return (
        <Badge variant="info" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1.5 animate-pulse" />
          New Order
        </Badge>
      );
    case 'confirmed':
      return (
        <Badge variant="default" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-brand-primary mr-1.5" />
          Confirmed
        </Badge>
      );
    case 'preparing':
      return (
        <Badge variant="warning" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1.5" />
          In Kitchen
        </Badge>
      );
    case 'ready':
      return (
        <Badge variant="success" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 mr-1.5" />
          Ready / Pickup
        </Badge>
      );
    case 'completed':
      return (
        <Badge variant="success" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 mr-1.5" />
          Delivered
        </Badge>
      );
    case 'cancelled':
      return (
        <Badge variant="danger" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-red-500 mr-1.5" />
          Cancelled
        </Badge>
      );
    case 'paid':
      return <Badge variant="success" className={className}>Paid</Badge>;
    case 'pending':
      return <Badge variant="warning" className={className}>Unpaid (COD)</Badge>;
    default:
      return <Badge variant="secondary" className={className}>{status}</Badge>;
  }
}
