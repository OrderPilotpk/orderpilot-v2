import { useEffect, useState } from 'react';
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
import { BusinessTypeBadge } from './BusinessTypeBadge';
import { useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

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
  billingModel?: 'pay_per_order' | 'monthly_subscription' | 'unclassified';
  lifecycleLabel?: string;
  lifecycleTitle?: string;
  access?: { new_managed_orders_allowed: boolean; restriction_reason: string | null };
  onSuspendClick: () => void;
  onApproveClick?: () => void;
  onArchiveClick?: () => void;
  onPurgeClick?: () => void;
  onImpersonate?: () => Promise<void>;
}

export function BusinessDetailHeader({
  business,
  billingModel,
  lifecycleLabel,
  lifecycleTitle,
  access,
  onSuspendClick,
  onApproveClick,
  onArchiveClick,
  onPurgeClick,
  onImpersonate,
}: BusinessDetailHeaderProps) {
  const navigate = useNavigate();
  const { impersonate } = useSuperAdminMutations();

  const [isImpersonatingLocal, setIsImpersonatingLocal] = useState(false);
  const [impersonateError, setImpersonateError] = useState<string | null>(null);
  const [isMoreActionsOpen, setIsMoreActionsOpen] = useState(false);
  const [copied, setCopied] = useState(false);
  useEffect(() => {
    const closeOnEscape = (event: KeyboardEvent) => { if (event.key === 'Escape') setIsMoreActionsOpen(false); };
    window.addEventListener('keydown', closeOnEscape);
    return () => window.removeEventListener('keydown', closeOnEscape);
  }, []);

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
        window.location.href = '/dashboard';
      }
    } catch (err: any) {
      const msg = err?.message || 'Failed to authenticate impersonation session with backend.';
      setImpersonateError(msg);
    } finally {
      setIsImpersonatingLocal(false);
    }
  };

  return (
    <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-4 mb-6">
      {/* Back button & Title Row */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-brand-border/60 pb-4">
        <div className="flex items-start gap-3">
          <button
            onClick={() => navigate('/admin/businesses')}
            className="p-2 rounded-xl text-brand-muted hover:text-brand-navy hover:bg-brand-bg border border-brand-border shrink-0 mt-0.5"
            title="Back to Businesses list"
          >
            <ArrowLeft className="w-4 h-4" />
          </button>
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <h1 className="text-xl sm:text-2xl font-bold text-brand-navy tracking-tight">{business.name}</h1>
              <BusinessTypeBadge type={business.type as any} />
              <span className="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-xs font-semibold text-slate-700">{billingModel === 'pay_per_order' ? 'Pay Per Order' : billingModel === 'monthly_subscription' ? 'Monthly Subscription' : billingModel === 'unclassified' ? 'Billing model needs review' : 'Billing model loading'}</span>
              {lifecycleLabel && <span className="rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-800">{lifecycleTitle || 'Lifecycle'}: {lifecycleLabel.replace(/_/g, ' ')}</span>}
              <span className={`rounded-full border px-2.5 py-0.5 text-xs font-semibold ${isOperationallyActive ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800'}`}>{isOperationallyActive ? 'Security active' : 'Security suspended'}</span>
              <span className={`rounded-full border px-2.5 py-0.5 text-xs font-semibold ${access?.new_managed_orders_allowed ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>{access ? access.new_managed_orders_allowed ? 'Operations allowed' : `Operations restricted${access.restriction_reason ? `: ${access.restriction_reason.replace(/_/g, ' ').toLowerCase()}` : ''}` : 'Access unavailable'}</span>
            </div>
            <p className="text-xs text-brand-muted mt-1 font-medium">{business.address}</p>
          </div>
        </div>

        {/* Action Buttons */}
        <div className="flex flex-wrap items-center gap-2.5 shrink-0 relative">
          {/* Primary Action: View as Business */}
          <button
            onClick={handleViewAsBusiness}
            disabled={isImpersonatingLocal}
            className="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-bold text-white bg-purple-600 hover:bg-purple-700 rounded-xl shadow-xs transition-colors disabled:opacity-50"
            title="Access this business dashboard with verified backend impersonation"
          >
            {isImpersonatingLocal ? (
              <Loader2 className="w-3.5 h-3.5 animate-spin" />
            ) : (
              <Eye className="w-3.5 h-3.5" />
            )}
            View as Business
          </button>

          {/* Overflow / More Actions */}
          {(onArchiveClick || onPurgeClick || business.status !== 'pending') && (
            <div className="relative">
              <button
                type="button"
                onClick={() => setIsMoreActionsOpen((prev) => !prev)}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-slate bg-brand-bg hover:bg-slate-200 rounded-xl border border-brand-border shadow-xs transition-colors"
                aria-haspopup="true"
                aria-expanded={isMoreActionsOpen}
              >
                <MoreHorizontal className="w-3.5 h-3.5" />
                <span>More Actions</span>
              </button>

              {isMoreActionsOpen && (
                <div className="absolute right-0 mt-1.5 w-48 bg-white rounded-xl shadow-lg border border-brand-border py-1 z-30">
                  {business.status !== 'pending' && <button type="button" onClick={() => { setIsMoreActionsOpen(false); onSuspendClick(); }} className="w-full text-left flex items-center gap-2 px-3.5 py-2 text-xs font-medium text-brand-navy hover:bg-brand-bg"><ShieldAlert className="h-3.5 w-3.5" />{isOperationallyActive ? 'Security suspend' : 'Review reactivation'}</button>}
                  {onArchiveClick && (
                    <button
                      type="button"
                      onClick={() => {
                        setIsMoreActionsOpen(false);
                        onArchiveClick();
                      }}
                      className="w-full text-left flex items-center gap-2 px-3.5 py-2 text-xs font-medium text-amber-800 hover:bg-amber-50"
                    >
                      <Archive className="w-3.5 h-3.5 text-amber-600" />
                      Archive Business
                    </button>
                  )}
                  {onPurgeClick && (
                    <button
                      type="button"
                      onClick={() => {
                        setIsMoreActionsOpen(false);
                        onPurgeClick();
                      }}
                      className="w-full text-left flex items-center gap-2 px-3.5 py-2 text-xs font-medium text-rose-700 hover:bg-rose-50"
                    >
                      <Trash2 className="w-3.5 h-3.5 text-rose-600" />
                      Delete Permanently
                    </button>
                  )}
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      {impersonateError && (
        <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-700 font-medium flex items-center justify-between">
          <div className="flex items-center gap-2">
            <AlertCircle className="w-4 h-4 text-rose-600 shrink-0" />
            <span>{impersonateError}</span>
          </div>
          <button
            type="button"
            onClick={() => setImpersonateError(null)}
            className="text-rose-500 hover:text-rose-700 font-bold ml-2"
          >
            ✕
          </button>
        </div>
      )}

      {business.status === 'pending' && (
        <div className="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-900 font-medium flex items-center justify-between gap-3">
          <div className="flex items-center gap-2">
            <Clock className="w-4 h-4 text-amber-600 shrink-0" />
            <span>
              Self-registered account is <strong>pending SuperAdmin approval</strong>.
            </span>
          </div>
          <button
            onClick={onApproveClick}
            disabled={!onApproveClick}
            className="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs transition-colors shrink-0"
          >
            Approve Registration
          </button>
        </div>
      )}

      {/* Business Metadata Bar */}
      <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-3 text-xs pt-1">
        <div>
          <span className="text-brand-muted font-medium flex items-center gap-1 mb-0.5">
            <User className="w-3.5 h-3.5 text-brand-primary" /> Owner
          </span>
          <span className="font-semibold text-brand-navy block truncate">{business.ownerName}</span>
        </div>

        <div>
          <span className="text-brand-muted font-medium flex items-center gap-1 mb-0.5">
            <Mail className="w-3.5 h-3.5 text-brand-primary" /> Email
          </span>
          <span className="font-semibold text-brand-navy block truncate" title={business.email}>
            {business.email}
          </span>
        </div>

        <div>
          <span className="text-brand-muted font-medium flex items-center gap-1 mb-0.5">
            <Phone className="w-3.5 h-3.5 text-brand-primary" /> Phone
          </span>
          <span className="font-semibold text-brand-navy block">{business.phone}</span>
        </div>

        <div>
          <span className="text-brand-muted font-medium block mb-0.5">Business ID</span>
          <button type="button" className="font-mono font-semibold text-brand-navy block break-all text-left hover:underline" onClick={async () => { try { await navigator.clipboard.writeText(business.id); setCopied(true); } catch { setCopied(false); } }} aria-label="Copy business ID">{business.id}</button>{copied && <span role="status" className="text-emerald-700">Copied</span>}
        </div>

        <div>
          <span className="text-brand-muted font-medium flex items-center gap-1 mb-0.5">
            <Calendar className="w-3.5 h-3.5 text-brand-primary" /> Created
          </span>
          <span className="font-semibold text-brand-navy block">{business.joinedAt}</span>
        </div>

        <div>
          <span className="text-brand-muted font-medium flex items-center gap-1 mb-0.5">
            <Clock className="w-3.5 h-3.5 text-brand-primary" /> Last Active
          </span>
          <span className="font-semibold text-brand-navy block">{business.lastActiveAt}</span>
        </div>
      </div>
    </div>
  );
}
