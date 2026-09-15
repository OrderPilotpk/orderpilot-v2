import { useState } from 'react';
import { ArrowLeft, ExternalLink, ShieldAlert, Eye, Mail, Phone, Calendar, Clock, User } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { Business } from '../mock/mockAdminData';
import { StatusBadge } from './StatusBadge';
import { BusinessTypeBadge } from './BusinessTypeBadge';

interface BusinessDetailHeaderProps {
  business: Business;
  onSuspendClick: () => void;
  onChangePlanClick: () => void;
}

export function BusinessDetailHeader({
  business,
  onSuspendClick,
  onChangePlanClick,
}: BusinessDetailHeaderProps) {
  const navigate = useNavigate();
  const [viewAsNotice, setViewAsNotice] = useState(false);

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
              <BusinessTypeBadge type={business.type} />
              <StatusBadge status={business.status} />
              <button
                onClick={onChangePlanClick}
                className="px-2.5 py-0.5 rounded-full text-xs font-bold bg-purple-100 text-purple-700 border border-purple-200 hover:bg-purple-200 transition-colors"
              >
                {business.plan} Plan
              </button>
            </div>
            <p className="text-xs text-brand-muted mt-1 font-medium">{business.address}</p>
          </div>
        </div>

        {/* Action Buttons */}
        <div className="flex flex-wrap items-center gap-2.5 shrink-0">
          <button
            onClick={() => {
              setViewAsNotice(true);
              setTimeout(() => setViewAsNotice(false), 4000);
            }}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border shadow-xs"
          >
            <Eye className="w-3.5 h-3.5 text-purple-600" />
            View as Business
          </button>

          <button
            onClick={() => navigate(`/dashboard`)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border shadow-xs"
          >
            <ExternalLink className="w-3.5 h-3.5 text-brand-primary" />
            Open Dashboard
          </button>

          <button
            onClick={onSuspendClick}
            className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold text-white rounded-xl shadow-xs transition-colors ${
              business.status === 'active' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'
            }`}
          >
            <ShieldAlert className="w-3.5 h-3.5" />
            {business.status === 'active' ? 'Suspend Business' : 'Reactivate Business'}
          </button>
        </div>
      </div>

      {/* Simulated View-As Toast Notification */}
      {viewAsNotice && (
        <div className="p-3 bg-purple-50 border border-purple-200 rounded-xl text-xs text-purple-800 flex items-center justify-between animate-in fade-in duration-150">
          <span className="font-semibold">
            Simulating Read-Only Admin Persona for <strong>{business.name}</strong>. Real impersonation tokens can be integrated in Backend Phase.
          </span>
          <button onClick={() => setViewAsNotice(false)} className="font-bold text-purple-900 hover:underline ml-2">
            Dismiss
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
          <span className="font-mono font-semibold text-brand-navy block">{business.id}</span>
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
