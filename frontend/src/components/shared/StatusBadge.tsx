import { Badge } from '../ui/badge';
import { OrderStatus, PaymentStatus } from '../../types';

interface StatusBadgeProps {
  status: OrderStatus | string;
  className?: string;
}

export function OrderStatusBadge({
  status,
  fulfillmentType,
  className,
}: {
  status: OrderStatus | string;
  fulfillmentType?: string;
  className?: string;
}) {
  switch (status.toLowerCase()) {
    case 'new':
      return (
        <Badge variant="info" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1.5 animate-pulse" />
          New Order
        </Badge>
      );
    case 'pending':
      return (
        <Badge variant="info" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1.5" />
          Pending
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
          Ready
        </Badge>
      );
    case 'completed': {
      const label =
        fulfillmentType === 'delivery'
          ? 'Delivered'
          : fulfillmentType === 'pickup'
          ? 'Collected'
          : 'Completed';
      return (
        <Badge variant="success" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 mr-1.5" />
          {label}
        </Badge>
      );
    }
    case 'cancelled':
      return (
        <Badge variant="danger" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-red-500 mr-1.5" />
          Cancelled
        </Badge>
      );
    default:
      return <Badge variant="secondary" className={className}>{status}</Badge>;
  }
}

export function PaymentStatusBadge({
  status,
  isCod,
  fulfillmentType,
  className,
}: {
  status: PaymentStatus | string;
  isCod?: boolean;
  fulfillmentType?: string;
  className?: string;
}) {
  switch (status.toLowerCase()) {
    case 'paid':
      return (
        <Badge variant="success" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 mr-1.5" />
          Paid
        </Badge>
      );
    case 'verification_pending':
      return (
        <Badge variant="warning" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1.5 animate-pulse" />
          Verification Pending
        </Badge>
      );
    case 'awaiting_receipt':
      return (
        <Badge variant="info" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1.5" />
          Awaiting Receipt
        </Badge>
      );
    case 'rejected':
      return (
        <Badge variant="danger" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-red-500 mr-1.5" />
          Payment Rejected
        </Badge>
      );
    case 'refunded':
      return <Badge variant="secondary" className={className}>Refunded</Badge>;
    case 'pending': {
      const label =
        fulfillmentType === 'dine_in' && isCod
          ? 'Unpaid (Pay at Table)'
          : isCod
          ? 'Unpaid (COD)'
          : 'Unpaid';
      return (
        <Badge variant="warning" className={className}>
          {label}
        </Badge>
      );
    }
    default:
      return <Badge variant="secondary" className={className}>{status}</Badge>;
  }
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
          Completed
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
      return (
        <Badge variant="success" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 mr-1.5" />
          Paid
        </Badge>
      );
    case 'verification_pending':
      return (
        <Badge variant="warning" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1.5 animate-pulse" />
          Verification Pending
        </Badge>
      );
    case 'awaiting_receipt':
      return (
        <Badge variant="info" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1.5" />
          Awaiting Receipt
        </Badge>
      );
    case 'rejected':
      return (
        <Badge variant="danger" className={className}>
          <span className="w-1.5 h-1.5 rounded-full bg-red-500 mr-1.5" />
          Rejected
        </Badge>
      );
    case 'refunded':
      return <Badge variant="secondary" className={className}>Refunded</Badge>;
    case 'pending':
      return <Badge variant="warning" className={className}>Pending</Badge>;
    default:
      return <Badge variant="secondary" className={className}>{status}</Badge>;
  }
}
