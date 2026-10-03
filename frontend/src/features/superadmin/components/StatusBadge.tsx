import { cn } from '../../../lib/utils';
import { BusinessStatus, WhatsAppStatus, TicketStatus, UserStatus } from '../mock/mockAdminData';

interface StatusBadgeProps {
  status: BusinessStatus | WhatsAppStatus | TicketStatus | UserStatus | 'indexed' | 'processing' | 'failed' | 'paid' | 'pending' | 'overdue' | string;
  className?: string;
}

export function StatusBadge({ status, className }: StatusBadgeProps) {
  const normalized = status.toLowerCase();

  let style = 'bg-gray-100 text-gray-700 border-gray-200';
  let label = status;

  switch (normalized) {
    case 'trial_expired':
    case 'trial expired':
    case 'expired':
      style = 'bg-rose-50 text-rose-700 border-rose-200/80 font-semibold';
      label = 'Trial Expired';
      break;

    case 'trial_active':
    case 'trial active':
    case 'trial':
      style = 'bg-amber-50 text-amber-700 border-amber-200/80 font-semibold';
      label = 'Trial Active';
      break;

    case 'archived':
      style = 'bg-slate-100 text-slate-700 border-slate-200 font-medium';
      label = 'Archived';
      break;

    case 'rejected':
      style = 'bg-rose-100 text-rose-800 border-rose-300 font-semibold';
      label = 'Rejected';
      break;

    case 'active':
    case 'connected':
    case 'complete':
    case 'indexed':
    case 'paid':
    case 'resolved':
      style = 'bg-emerald-50 text-emerald-700 border-emerald-200/80 font-semibold';
      label = status === 'active' ? 'Active' : status === 'connected' ? 'Connected' : status === 'indexed' ? 'Indexed' : status === 'paid' ? 'Paid' : status === 'resolved' ? 'Resolved' : 'Complete';
      break;

    case 'setup_pending':
    case 'processing':
    case 'pending':
    case 'pending_approval':
    case 'pending approval':
    case 'in_progress':
    case 'open':
      style = 'bg-amber-50 text-amber-700 border-amber-200/80 font-semibold';
      label = status === 'setup_pending' ? 'Setup Pending' : status === 'in_progress' ? 'In Progress' : status === 'processing' ? 'Processing' : status === 'open' ? 'Open' : (normalized.includes('pending') ? 'Pending Approval' : 'Pending');
      break;

    case 'suspended':
    case 'disconnected':
    case 'failed':
    case 'overdue':
    case 'disabled':
    case 'cancelled':
      style = 'bg-rose-50 text-rose-700 border-rose-200/80 font-semibold';
      label = status === 'suspended' ? 'Suspended' : status === 'disconnected' ? 'Disconnected' : status === 'failed' ? 'Failed' : status === 'disabled' ? 'Disabled' : status === 'overdue' ? 'Overdue' : 'Cancelled';
      break;

    default:
      style = 'bg-slate-100 text-slate-700 border-slate-200 font-medium';
      label = status;
      break;
  }

  let dotColor = 'bg-slate-400';
  if (normalized === 'trial_expired' || normalized === 'trial expired' || normalized === 'expired') {
    dotColor = 'bg-rose-500';
  } else if (normalized === 'trial_active' || normalized === 'trial active' || normalized === 'trial') {
    dotColor = 'bg-amber-500';
  } else if (normalized === 'active' || normalized === 'connected' || normalized === 'complete' || normalized === 'paid' || normalized === 'resolved') {
    dotColor = 'bg-emerald-500';
  } else if (normalized.includes('pending') || normalized === 'in_progress' || normalized === 'setup_pending' || normalized === 'open') {
    dotColor = 'bg-amber-500';
  } else if (normalized === 'suspended' || normalized === 'disconnected' || normalized === 'failed' || normalized === 'rejected' || normalized === 'disabled' || normalized === 'cancelled' || normalized === 'overdue') {
    dotColor = 'bg-rose-500';
  } else if (normalized === 'archived') {
    dotColor = 'bg-slate-400';
  }

  return (
    <span
      className={cn(
        'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs border tracking-tight shrink-0 select-none',
        style,
        className
      )}
    >
      <span className={cn('w-1.5 h-1.5 rounded-full', dotColor)} />
      {label}
    </span>
  );
}
