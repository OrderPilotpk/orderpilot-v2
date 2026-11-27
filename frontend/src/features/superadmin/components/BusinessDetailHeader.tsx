import { useState } from 'react';
import {
  ArrowLeft,
  ShieldAlert,
  Eye,
  Mail,
  Phone,
  Calendar,
  Clock,
  User,
  Archive,
  Trash2,
  MoreHorizontal,
  Loader2,
  AlertCircle,
} from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { StatusBadge } from './StatusBadge';
import { BusinessTypeBadge } from './BusinessTypeBadge';
import { useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

/** Full-page navigation, kept in one place so a test can observe it without leaving the page. */
export const ownerDashboardNavigation = {
  open: (url: string) => window.location.assign(url),
};

interface BusinessHeaderModel {
  id: string;
  name: string;
  type: string;
  ownerName: string;
  email: string;
  phone: string;
  status: string;
  isActive?: boolean;
  plan: string;
  address: string;
  joinedAt: string;
  lastActiveAt: string;
}

interface BusinessDetailHeaderProps {
  business: BusinessHeaderModel;
  onSuspendClick: () => void;
  onApproveClick?: () => void;
  onArchiveClick?: () => void;
  onPurgeClick?: () => void;
  onImpersonate?: () => Promise<void>;
}

export function BusinessDetailHeader({
  business,
  onSuspendClick,
  onApproveClick,
  onArchiveClick,
  onPurgeClick,
  onImpersonate,
}: BusinessDetailHeaderProps) {
  const navigate = useNavigate();
  const { impersonate } = useSuperAdminMutations();

  const [isImpersonatingLocal, setIsImpersonatingLocal] = useState(false);
  // True from the moment the server accepted the request until the browser has left this page for the owner dashboard.
  const [isOpeningDashboard, setIsOpeningDashboard] = useState(false);
  const [impersonateError, setImpersonateError] = useState<string | null>(null);
  const [isMoreActionsOpen, setIsMoreActionsOpen] = useState(false);

  const isOperationallyActive =
    business.isActive !== undefined
      ? business.isActive
      : business.status === 'active';

  const handleViewAsBusiness = async () => {
    setImpersonateError(null);
    setIsImpersonatingLocal(true);
    try {
      if (onImpersonate) {
        await onImpersonate();
      } else {
        const res = await impersonate(business.id);
        if (!res || !res.business || String(res.business.id) !== String(business.id)) {
          throw new Error('Impersonation handshake failed to verify business context.');
        }
        localStorage.setItem('orderpilot_business_id', business.id);
        localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
        localStorage.setItem('orderpilot_impersonated_business_name', business.name);
        // Keep a visible "opening" state on screen while the browser loads the dashboard, so the page never goes blank.
        setIsOpeningDashboard(true);
        ownerDashboardNavigation.open('/dashboard');
        return;
      }
      setIsImpersonatingLocal(false);
    } catch (err: any) {
      const msg = err?.message || 'Failed to authenticate impersonation session with backend.';
      setImpersonateError(msg);
      setIsImpersonatingLocal(false);
    }
  };

  const handleMainActionButtonClick = () => {
    if (business.status === 'pending' && onApproveClick) {
      onApproveClick();
    } else {
      onSuspendClick();
    }
  };

  const planLabel =
    !business.plan || business.plan === 'Unassigned' || business.plan === 'No active plan'
      ? 'No active plan'
      : business.plan.includes('Plan') || business.plan.includes('Trial')
      ? business.plan
      : `${business.plan} Plan`;

  const btn = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold transition-colors disabled:opacity-50 sm:min-h-10';

  return (
    <div className="mb-6 space-y-4 rounded-xl border border-line bg-paper p-5">
      {isOpeningDashboard && (
        <div
          role="status"
          data-testid="opening-owner-dashboard"
          className="fixed inset-0 z-50 flex flex-col items-center justify-center gap-3 bg-paper text-ink"
        >
          <Loader2 className="h-8 w-8 animate-spin text-accent" aria-hidden="true" />
          <p className="text-base font-semibold">Opening {business.name} as its owner…</p>
          <p className="text-sm text-ink-muted">This takes a few seconds.</p>
        </div>
      )}
      <div className="flex flex-col justify-between gap-4 border-b border-line pb-4 md:flex-row md:items-start">
        <div className="flex items-start gap-3">
          <button
            type="button"
            onClick={() => navigate('/admin/businesses')}
            aria-label="Back to businesses"
            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-line text-ink-muted hover:bg-counter hover:text-ink sm:h-10 sm:w-10"
          >
            <ArrowLeft className="h-4 w-4" />
          </button>
          <div className="min-w-0">
            <h1 className="text-2xl font-semibold tracking-tight text-ink">{business.name}</h1>
            <div className="mt-1.5 flex flex-wrap items-center gap-2">
              <StatusBadge status={business.status} />
              <BusinessTypeBadge type={business.type as any} />
              <span className="text-sm text-ink-muted">· {planLabel}</span>
            </div>
            {business.address && <p className="mt-1 text-sm text-ink-muted">{business.address}</p>}
          </div>
        </div>

        <div className="relative flex shrink-0 flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={handleViewAsBusiness}
            disabled={isImpersonatingLocal}
            className={`${btn} border border-line-strong bg-paper text-ink hover:bg-counter`}
            title="Open this business dashboard as its owner (verified on the server first)"
          >
            {isImpersonatingLocal ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Eye className="h-4 w-4" aria-hidden="true" />}
            View as business
          </button>

          <button
            type="button"
            onClick={handleMainActionButtonClick}
            className={`${btn} ${
              business.status === 'pending'
                ? 'bg-accent text-accent-on hover:bg-accent-strong'
                : isOperationallyActive
                ? 'border border-danger/40 bg-paper text-danger hover:bg-danger-soft'
                : 'bg-accent text-accent-on hover:bg-accent-strong'
            }`}
          >
            <ShieldAlert className="h-4 w-4" aria-hidden="true" />
            {business.status === 'pending' ? 'Approve and start free trial' : isOperationallyActive ? 'Suspend business…' : 'Reactivate business…'}
          </button>

          {(onArchiveClick || onPurgeClick) && (
            <div className="relative">
              <button
                type="button"
                onClick={() => setIsMoreActionsOpen((prev) => !prev)}
                className={`${btn} border border-line-strong bg-paper text-ink hover:bg-counter`}
                aria-haspopup="menu"
                aria-expanded={isMoreActionsOpen}
              >
                <MoreHorizontal className="h-4 w-4" aria-hidden="true" />
                <span>More actions</span>
              </button>

              {isMoreActionsOpen && (
                <div role="menu" className="absolute right-0 z-30 mt-1.5 w-60 space-y-1 rounded-xl border border-line bg-paper p-1.5 shadow-raised">
                  <p className="px-3 pt-1 text-xs font-medium text-ink-muted">These ask you to confirm</p>
                  {onArchiveClick && (
                    <button
                      type="button"
                      role="menuitem"
                      onClick={() => {
                        setIsMoreActionsOpen(false);
                        onArchiveClick();
                      }}
                      className="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm text-danger hover:bg-danger-soft sm:min-h-10"
                    >
                      <Archive className="h-4 w-4" aria-hidden="true" />
                      Archive business…
                    </button>
                  )}
                  {onPurgeClick && (
                    <button
                      type="button"
                      role="menuitem"
                      onClick={() => {
                        setIsMoreActionsOpen(false);
                        onPurgeClick();
                      }}
                      className="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm text-danger hover:bg-danger-soft sm:min-h-10"
                    >
                      <Trash2 className="h-4 w-4" aria-hidden="true" />
                      Delete permanently…
                    </button>
                  )}
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      {impersonateError && (
        <div role="alert" className="flex items-center justify-between gap-3 rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-ink">
          <span className="flex items-center gap-2">
            <AlertCircle className="h-4 w-4 shrink-0 text-danger" aria-hidden="true" />
            {impersonateError}
          </span>
          <button
            type="button"
            onClick={() => setImpersonateError(null)}
            aria-label="Dismiss"
            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-muted hover:bg-paper sm:h-9 sm:w-9"
          >
            ✕
          </button>
        </div>
      )}

      {business.status === 'pending' && (
        <div className="flex flex-col gap-3 rounded-lg border border-warning/30 bg-warning-soft p-3.5 text-sm text-ink sm:flex-row sm:items-center sm:justify-between">
          <span className="flex items-center gap-2">
            <Clock className="h-4 w-4 shrink-0 text-warning" aria-hidden="true" />
            This business signed up on its own and is waiting for your approval to start a free trial.
          </span>
          <button type="button" onClick={onApproveClick || handleMainActionButtonClick} className={`${btn} shrink-0 bg-accent text-accent-on hover:bg-accent-strong`}>
            Approve and start free trial
          </button>
        </div>
      )}

      <dl className="grid grid-cols-1 gap-x-6 gap-y-3 pt-1 text-sm sm:grid-cols-3 lg:grid-cols-6">
        <div className="min-w-0">
          <dt className="flex items-center gap-1 text-xs text-ink-muted"><User className="h-3.5 w-3.5" aria-hidden="true" /> Owner</dt>
          <dd className="truncate font-medium text-ink">{business.ownerName}</dd>
        </div>
        <div className="min-w-0">
          <dt className="flex items-center gap-1 text-xs text-ink-muted"><Mail className="h-3.5 w-3.5" aria-hidden="true" /> Email</dt>
          <dd className="truncate font-medium text-ink" title={business.email}>{business.email}</dd>
        </div>
        <div className="min-w-0">
          <dt className="flex items-center gap-1 text-xs text-ink-muted"><Phone className="h-3.5 w-3.5" aria-hidden="true" /> Phone</dt>
          <dd className="font-medium text-ink">{business.phone}</dd>
        </div>
        <div className="min-w-0">
          <dt className="text-xs text-ink-muted">Business ID</dt>
          <dd className="truncate font-mono text-xs text-ink" title={business.id}>{business.id}</dd>
        </div>
        <div className="min-w-0">
          <dt className="flex items-center gap-1 text-xs text-ink-muted"><Calendar className="h-3.5 w-3.5" aria-hidden="true" /> Created</dt>
          <dd className="font-medium text-ink">{business.joinedAt}</dd>
        </div>
        <div className="min-w-0">
          <dt className="flex items-center gap-1 text-xs text-ink-muted"><Clock className="h-3.5 w-3.5" aria-hidden="true" /> Last active</dt>
          <dd className="font-medium text-ink">{business.lastActiveAt}</dd>
        </div>
      </dl>
    </div>
  );
}
