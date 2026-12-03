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
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-line space-y-5">
        <div className="flex items-center justify-between border-b border-line/60 pb-3">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-full bg-accent flex items-center justify-center text-sm font-bold text-white shadow-inner">
              {user.name.charAt(0)}
            </div>
            <div>
              <div className="flex items-center gap-2">
                <h2 className="text-base font-bold text-ink">{user.name}</h2>
                {user.role === 'Owner' && (
                  <span className="text-xs font-bold px-2 py-0.5 rounded bg-warning-soft text-warning border border-warning/30">
                    Business Owner
                  </span>
                )}
              </div>
              <p className="text-xs text-ink-muted">{user.role} Account</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1 rounded-lg text-ink-muted hover:text-ink">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* User Info Grid */}
        <div className="grid grid-cols-2 gap-3.5 bg-counter/60 p-4 rounded-xl border border-line/60 text-xs">
          <div>
            <span className="text-ink-muted flex items-center gap-1 font-medium mb-1">
              <Mail className="w-3.5 h-3.5 text-accent" /> Email
            </span>
            <span className="font-semibold text-ink truncate block">{user.email}</span>
          </div>

          <div>
            <span className="text-ink-muted flex items-center gap-1 font-medium mb-1">
              <Phone className="w-3.5 h-3.5 text-accent" /> Phone
            </span>
            <span className="font-semibold text-ink">{user.phone}</span>
          </div>

          <div>
            <span className="text-ink-muted flex items-center gap-1 font-medium mb-1">
              <Building2 className="w-3.5 h-3.5 text-accent" /> Business
            </span>
            <span className="font-semibold text-ink">{user.businessName || 'Platform Super Admin'}</span>
          </div>

          <div>
            <span className="text-ink-muted flex items-center gap-1 font-medium mb-1">
              <Clock className="w-3.5 h-3.5 text-accent" /> Account Status
            </span>
            <StatusBadge status={user.status} />
          </div>

          <div>
            <span className="text-ink-muted flex items-center gap-1 font-medium mb-1">
              <Calendar className="w-3.5 h-3.5 text-accent" /> Joined Date
            </span>
            <span className="font-semibold text-ink">{user.joinedAt}</span>
          </div>

          <div>
            <span className="text-ink-muted flex items-center gap-1 font-medium mb-1">
              <Activity className="w-3.5 h-3.5 text-accent" /> Last Login
            </span>
            <span className="font-semibold text-ink">{user.lastLoginAt}</span>
          </div>
        </div>

        {/* Recent Activity */}
        <div className="space-y-2">
          <h3 className="text-xs font-bold text-ink">Recent Account Activity</h3>
          <div className="bg-paper border border-line/80 rounded-xl p-3 space-y-2 text-xs">
            <div className="flex items-center justify-between py-1 border-b border-line/40">
              <span className="font-medium text-ink">Logged in to workspace</span>
              <span className="text-ink-muted">{user.lastLoginAt}</span>
            </div>
            <div className="flex items-center justify-between py-1 border-b border-line/40">
              <span className="font-medium text-ink">Updated catalog / store settings</span>
              <span className="text-ink-muted">1 day ago</span>
            </div>
            <div className="flex items-center justify-between py-1">
              <span className="font-medium text-ink">Viewed WhatsApp inbox</span>
              <span className="text-ink-muted">2 days ago</span>
            </div>
          </div>
        </div>

        {/* Quick Admin Actions */}
        <div className="flex flex-wrap items-center justify-between gap-2.5 pt-3 border-t border-line/60">
          <button
            onClick={() => onSendReset && onSendReset(user.email)}
            className="px-3.5 py-2 text-xs font-semibold text-ink bg-paper hover:bg-counter rounded-lg border border-line flex items-center gap-1.5"
          >
            <KeyRound className="w-3.5 h-3.5 text-accent" />
            Send Password Reset Link
          </button>

          {onToggleStatus && (
            <button
              onClick={() => onToggleStatus(user.id, user.status === 'active' ? 'disabled' : 'active')}
              className={`px-3.5 py-2 text-xs font-semibold text-white rounded-lg flex items-center gap-1.5 ${
                user.status === 'active' ? 'bg-danger hover:bg-danger' : 'bg-accent hover:bg-accent-strong'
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
