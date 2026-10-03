import { useState } from 'react';
import { ArrowLeft, ShieldAlert, Eye, Mail, Phone, Calendar, Clock, User, Archive, Trash2 } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { Business } from '../mock/mockAdminData';
import { StatusBadge } from './StatusBadge';
import { BusinessTypeBadge } from './BusinessTypeBadge';

interface BusinessDetailHeaderProps {
  business: Business;
  onSuspendClick: () => void;
  onApproveClick?: () => void;
  onArchiveClick?: () => void;
  onPurgeClick?: () => void;
}

export function BusinessDetailHeader({
  business,
  onSuspendClick,
  onApproveClick,
  onArchiveClick,
  onPurgeClick,
}: BusinessDetailHeaderProps) {
  const navigate = useNavigate();

  const handleViewAsBusiness = () => {
    localStorage.setItem('orderpilot_business_id', business.id);
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    localStorage.setItem('orderpilot_impersonated_business_name', business.name);
    
    window.location.href = '/dashboard';
  };

  const handleMainActionButtonClick = () => {
    if (business.status === 'pending' && onApproveClick) {
      onApproveClick();
    } else {
      onSuspendClick();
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
              <BusinessTypeBadge type={business.type} />
              <StatusBadge status={business.status} />
              <span className="px-2.5 py-0.5 rounded-full text-xs font-bold bg-purple-100 text-purple-700 border border-purple-200">
                {business.plan.includes('Plan') || business.plan.includes('Trial') ? business.plan : `${business.plan} Plan`}
              </span>
            </div>
            <p className="text-xs text-brand-muted mt-1 font-medium">{business.address}</p>
          </div>
        </div>

        {/* Action Buttons */}
        <div className="flex flex-wrap items-center gap-2.5 shrink-0">
          <button
            onClick={handleViewAsBusiness}
            className="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-bold text-purple-700 bg-purple-50 hover:bg-purple-100 rounded-xl border border-purple-200 shadow-xs transition-colors"
            title="Access this business dashboard directly without login"
          >
            <Eye className="w-3.5 h-3.5 text-purple-600" />
            View as Business
          </button>

          <button
            onClick={handleMainActionButtonClick}
            className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold text-white rounded-xl shadow-xs transition-colors ${
              business.status === 'pending'
                ? 'bg-emerald-600 hover:bg-emerald-700'
                : ((business.isActive !== undefined ? business.isActive : business.status === 'active')
                  ? 'bg-rose-600 hover:bg-rose-700'
                  : 'bg-emerald-600 hover:bg-emerald-700')
            }`}
          >
            <ShieldAlert className="w-3.5 h-3.5" />
            {business.status === 'pending'
              ? 'Approve & Start 3-Day Trial'
              : ((business.isActive !== undefined ? business.isActive : business.status === 'active')
                ? 'Suspend Business'
                : 'Reactivate Business')}
          </button>

          {onArchiveClick && (
            <button
              onClick={onArchiveClick}
              className="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold text-amber-800 bg-amber-50 hover:bg-amber-100 rounded-xl border border-amber-200 shadow-xs transition-colors"
              title="Soft-delete & move to Archived list"
            >
              <Archive className="w-3.5 h-3.5 text-amber-600" />
              Archive
            </button>
          )}

          {onPurgeClick && (
            <button
              onClick={onPurgeClick}
              className="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold text-rose-800 bg-rose-50 hover:bg-rose-100 rounded-xl border border-rose-200 shadow-xs transition-colors"
              title="Permanently purge store from database"
            >
              <Trash2 className="w-3.5 h-3.5 text-rose-600" />
              Delete Permanently
            </button>
          )}
        </div>
      </div>

      {business.status === 'pending' && (
        <div className="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-900 font-medium flex items-center justify-between gap-3">
          <div className="flex items-center gap-2">
            <Clock className="w-4 h-4 text-amber-600 shrink-0" />
            <span>Self-registered account is <strong>pending SuperAdmin approval</strong> for a 3-Day Free Trial on the Business Plan.</span>
          </div>
          <button
            onClick={onApproveClick || handleMainActionButtonClick}
            className="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs transition-colors shrink-0"
          >
            Approve & Start 3-Day Trial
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
