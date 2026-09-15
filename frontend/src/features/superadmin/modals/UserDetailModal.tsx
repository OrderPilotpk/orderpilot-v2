import { User } from '../mock/mockAdminData';
import { X, Mail, Phone, Building2, Calendar, Clock, Activity, KeyRound, ShieldAlert } from 'lucide-react';
import { StatusBadge } from '../components/StatusBadge';

interface UserDetailModalProps {
  user: User | null;
  isOpen: boolean;
  onClose: () => void;
  onToggleStatus?: (userId: string, newStatus: 'active' | 'disabled') => void;
  onSendReset?: (userEmail: string) => void;
}

export function UserDetailModal({ user, isOpen, onClose, onToggleStatus, onSendReset }: UserDetailModalProps) {
  if (!isOpen || !user) return null;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-brand-border space-y-5">
        <div className="flex items-center justify-between border-b border-brand-border/60 pb-3">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-full bg-purple-600 flex items-center justify-center text-sm font-bold text-white shadow-inner">
              {user.name.charAt(0)}
            </div>
            <div>
              <div className="flex items-center gap-2">
                <h2 className="text-base font-bold text-brand-navy">{user.name}</h2>
                {user.role === 'Owner' && (
                  <span className="text-[10px] font-bold px-2 py-0.2 rounded bg-amber-100 text-amber-800 border border-amber-200">
                    Business Owner
                  </span>
                )}
              </div>
              <p className="text-xs text-brand-muted">{user.role} Account</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-brand-muted hover:text-brand-navy">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* User Info Grid */}
        <div className="grid grid-cols-2 gap-3.5 bg-brand-bg/60 p-4 rounded-xl border border-brand-border/60 text-xs">
          <div>
            <span className="text-brand-muted flex items-center gap-1 font-medium mb-1">
              <Mail className="w-3.5 h-3.5 text-brand-primary" /> Email
            </span>
            <span className="font-semibold text-brand-navy truncate block">{user.email}</span>
          </div>

          <div>
            <span className="text-brand-muted flex items-center gap-1 font-medium mb-1">
              <Phone className="w-3.5 h-3.5 text-brand-primary" /> Phone
            </span>
            <span className="font-semibold text-brand-navy">{user.phone}</span>
          </div>

          <div>
            <span className="text-brand-muted flex items-center gap-1 font-medium mb-1">
              <Building2 className="w-3.5 h-3.5 text-brand-primary" /> Business
            </span>
            <span className="font-semibold text-brand-navy">{user.businessName || 'Platform Super Admin'}</span>
          </div>

          <div>
            <span className="text-brand-muted flex items-center gap-1 font-medium mb-1">
              <Clock className="w-3.5 h-3.5 text-brand-primary" /> Account Status
            </span>
            <StatusBadge status={user.status} />
          </div>

          <div>
            <span className="text-brand-muted flex items-center gap-1 font-medium mb-1">
              <Calendar className="w-3.5 h-3.5 text-brand-primary" /> Joined Date
            </span>
            <span className="font-semibold text-brand-navy">{user.joinedAt}</span>
          </div>

          <div>
            <span className="text-brand-muted flex items-center gap-1 font-medium mb-1">
              <Activity className="w-3.5 h-3.5 text-brand-primary" /> Last Login
            </span>
            <span className="font-semibold text-brand-navy">{user.lastLoginAt}</span>
          </div>
        </div>

        {/* Recent Activity */}
        <div className="space-y-2">
          <h3 className="text-xs font-bold text-brand-navy uppercase tracking-wider">Recent Account Activity</h3>
          <div className="bg-white border border-brand-border/80 rounded-xl p-3 space-y-2 text-xs">
            <div className="flex items-center justify-between py-1 border-b border-brand-border/40">
              <span className="font-medium text-brand-navy">Logged in to workspace</span>
              <span className="text-brand-muted">{user.lastLoginAt}</span>
            </div>
            <div className="flex items-center justify-between py-1 border-b border-brand-border/40">
              <span className="font-medium text-brand-navy">Updated catalog / store settings</span>
              <span className="text-brand-muted">1 day ago</span>
            </div>
            <div className="flex items-center justify-between py-1">
              <span className="font-medium text-brand-navy">Viewed WhatsApp inbox</span>
              <span className="text-brand-muted">2 days ago</span>
            </div>
          </div>
        </div>

        {/* Quick Admin Actions */}
        <div className="flex flex-wrap items-center justify-between gap-2.5 pt-3 border-t border-brand-border/60">
          <button
            onClick={() => onSendReset && onSendReset(user.email)}
            className="px-3.5 py-2 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-xl border border-brand-border shadow-xs flex items-center gap-1.5"
          >
            <KeyRound className="w-3.5 h-3.5 text-brand-primary" />
            Send Password Reset Link
          </button>

          {onToggleStatus && (
            <button
              onClick={() => onToggleStatus(user.id, user.status === 'active' ? 'disabled' : 'active')}
              className={`px-3.5 py-2 text-xs font-semibold text-white rounded-xl shadow-xs flex items-center gap-1.5 ${
                user.status === 'active' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'
              }`}
            >
              <ShieldAlert className="w-3.5 h-3.5" />
              {user.status === 'active' ? 'Disable Account' : 'Enable Account'}
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
