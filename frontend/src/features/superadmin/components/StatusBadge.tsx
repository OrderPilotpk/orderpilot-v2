import { cn } from '../../../lib/utils';
import { BusinessStatus, WhatsAppStatus, TicketStatus, UserStatus } from '../mock/mockAdminData';

interface StatusBadgeProps {
  status: BusinessStatus | WhatsAppStatus | TicketStatus | UserStatus | 'indexed' | 'processing' | 'failed' | 'paid' | 'pending' | 'overdue' | string;
  className?: string;
}

type Tone = 'neutral' | 'success' | 'warning' | 'danger';

const TONE: Record<Tone, string> = {
  neutral: 'border-line bg-counter text-ink',
  success: 'border-success/20 bg-success-soft text-success',
  warning: 'border-warning/20 bg-warning-soft text-warning',
  danger: 'border-danger/20 bg-danger-soft text-danger',
};

/** Every status the SuperAdmin screens show, in plain sentence case, with the tone that carries its meaning. */
const KNOWN: Record<string, [string, Tone]> = {
  trial_expired: ['Trial expired', 'danger'],
  'trial expired': ['Trial expired', 'danger'],
  expired: ['Trial expired', 'danger'],
  trial_active: ['Trial active', 'warning'],
  'trial active': ['Trial active', 'warning'],
  trial: ['Trial active', 'warning'],
  archived: ['Archived', 'neutral'],
  rejected: ['Rejected', 'danger'],
  active: ['Active', 'success'],
  connected: ['Connected', 'success'],
  complete: ['Complete', 'success'],
  indexed: ['Indexed', 'success'],
  paid: ['Paid', 'success'],
  resolved: ['Resolved', 'success'],
  setup_pending: ['Setup pending', 'warning'],
  processing: ['Processing', 'warning'],
  pending: ['Pending', 'warning'],
  pending_approval: ['Pending approval', 'warning'],
  'pending approval': ['Pending approval', 'warning'],
  in_progress: ['In progress', 'warning'],
  open: ['Open', 'warning'],
  suspended: ['Suspended', 'danger'],
  disconnected: ['Disconnected', 'danger'],
  failed: ['Failed', 'danger'],
  overdue: ['Overdue', 'danger'],
  disabled: ['Disabled', 'danger'],
  cancelled: ['Cancelled', 'danger'],
};

/** A status label: four tones (neutral, success, warning, danger), soft background and strong text, no dot, no pulse. */
export function StatusBadge({ status, className }: StatusBadgeProps) {
  const known = KNOWN[status.toLowerCase()];
  // An unknown status is shown as words, never as a raw code.
  const label = known ? known[0] : status.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
  const tone: Tone = known ? known[1] : 'neutral';

  return (
    <span
      className={cn(
        'inline-flex shrink-0 select-none items-center rounded-full border px-2.5 py-0.5 text-xs font-semibold',
        TONE[tone],
        className,
      )}
    >
      {label}
    </span>
  );
}
