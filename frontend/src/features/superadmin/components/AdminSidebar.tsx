import { useState } from 'react';
import { NavLink, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  Building2,
  Users,
  CreditCard,
  WalletCards,
  MessageSquare,
  Cpu,
  HelpCircle,
  History,
  Settings,
  ShieldCheck,
  ArrowLeft,
  LogOut,
  ChevronDown,
  Sparkles,
  AlertTriangle,
} from 'lucide-react';
import { cn } from '../../../lib/utils';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { authApi } from '../../../api/auth.api';
import { useAdminNotifications } from '../../../hooks/useAdminNotifications';


interface AdminSidebarProps {
  onNavClick?: () => void;
  className?: string;
}

interface NavSection {
  title?: string;
  items: {
    to: string;
    label: string;
    icon: any;
    end?: boolean;
    badge?: string;
    /** Where the link goes while the badge is showing (for example straight to the waiting payments). */
    badgeTo?: string;
  }[];
}

export function AdminSidebar({ onNavClick, className }: AdminSidebarProps) {
  const navigate = useNavigate();
  const { currentUser, clearAuth } = useWorkspaceStore();
  const [profileDropdownOpen, setProfileDropdownOpen] = useState(false);
  const { pendingPaymentCount, pendingWalletTopUpCount, openIssueCount } = useAdminNotifications();
  const financeWaiting = pendingPaymentCount + pendingWalletTopUpCount;

  const navSections: NavSection[] = [
    {
      items: [
        { to: '/admin', label: 'Dashboard', icon: LayoutDashboard, end: true },
      ],
    },
    {
      title: 'MANAGEMENT',
      items: [
        { to: '/admin/businesses', label: 'Businesses', icon: Building2 },
        { to: '/admin/users', label: 'Users', icon: Users },
      ],
    },
    {
      title: 'PLATFORM',
      items: [
        {
          to: '/admin/finance', label: 'Finance', icon: WalletCards,
          // Payments waiting for verification: the number shows here, and the link then opens them directly.
          badge: financeWaiting > 0 ? String(financeWaiting > 99 ? '99+' : financeWaiting) : undefined,
          badgeTo: pendingPaymentCount > 0 ? '/admin/finance?section=legacy&view=payments' : '/admin/finance?section=wallets',
        },
        {
          to: '/admin/issues', label: 'Business Issues', icon: AlertTriangle,
          badge: openIssueCount > 0 ? String(openIssueCount > 99 ? '99+' : openIssueCount) : undefined,
        },
        { to: '/admin/whatsapp', label: 'WhatsApp', icon: MessageSquare },
        { to: '/admin/ai-monitoring', label: 'AI Monitoring', icon: Cpu },
      ],
    },
    {
      title: 'AUDIT & LOGS',
      items: [
        { to: '/admin/activity', label: 'Activity Logs', icon: History },
      ],
    },
    {
      title: 'SYSTEM',
      items: [
        { to: '/admin/settings', label: 'Settings', icon: Settings },
      ],
    },
  ];

  const handleLogout = async () => {
    clearAuth();
    navigate('/login', { replace: true });
    try {
      await authApi.logout();
    } catch {
      // Ignore background logout network errors
    }
  };


  return (
    <aside
      className={cn(
        'w-64 bg-brand-navy text-white flex flex-col h-full border-r border-brand-navy-hover shrink-0 select-none',
        className
      )}
    >
      {/* Brand Header */}
      <div className="p-4 border-b border-white/10 flex items-center justify-between">
        <div className="flex items-center gap-3">
          <div className="w-9 h-9 rounded-xl bg-brand-primary flex items-center justify-center text-white shadow-md shadow-brand-primary/20">
            <ShieldCheck className="w-5 h-5" />
          </div>
          <div>
            <div className="flex items-center gap-1.5 font-bold text-base tracking-tight text-white">
              <span>OrderPilot</span>
              <span className="text-[10px] uppercase font-bold px-1.5 py-0.5 rounded bg-brand-primary/30 text-emerald-300 border border-brand-primary/40">
                ADMIN
              </span>
            </div>
            <p className="text-xs text-slate-400 font-medium">Super Admin Console</p>
          </div>
        </div>
      </div>

      {/* Navigation Links */}
      <div className="flex-1 overflow-y-auto px-3 py-4 space-y-5">
        {navSections.map((section, sIdx) => (
          <div key={sIdx} className="space-y-1">
            {section.title && (
              <div className="px-3 text-[10px] font-bold tracking-wider uppercase text-slate-400 mb-1.5">
                {section.title}
              </div>
            )}
            {section.items.map((item) => {
              const Icon = item.icon;
              return (
                <NavLink
                  key={item.to}
                  to={item.badge && item.badgeTo ? item.badgeTo : item.to}
                  end={item.end}
                  onClick={onNavClick}
                  className={({ isActive }) =>
                    cn(
                      'flex items-center justify-between px-3 py-2 rounded-lg text-xs font-semibold transition-all duration-150',
                      isActive
                        ? 'bg-brand-primary text-white shadow-sm'
                        : 'text-slate-300 hover:text-white hover:bg-white/10'
                    )
                  }
                >
                  <div className="flex items-center gap-2.5">
                    <Icon className="w-4 h-4 shrink-0" />
                    <span>{item.label}</span>
                  </div>
                  {item.badge && (
                    <span
                      aria-label={`${item.badge} waiting`}
                      className="px-1.5 py-0.2 rounded-full text-[10px] font-bold bg-amber-500/30 text-amber-300 border border-amber-400/30"
                    >
                      {item.badge}
                    </span>
                  )}
                </NavLink>
              );
            })}
          </div>
        ))}
      </div>

      {/* Bottom Profile Footer */}

      <div className="p-3 border-t border-white/10 bg-black/20 relative">
        <div
          onClick={() => setProfileDropdownOpen(!profileDropdownOpen)}
          className="flex items-center justify-between p-2 rounded-lg hover:bg-white/10 cursor-pointer transition-colors"
        >
          <div className="flex items-center gap-2.5 min-w-0">
            <div className="w-8 h-8 rounded-full bg-brand-primary/80 flex items-center justify-center text-xs font-bold text-white shrink-0 border border-emerald-400/40">
              SA
            </div>
            <div className="min-w-0">
              <p className="text-xs font-bold text-white truncate">Super Admin</p>
              <p className="text-[11px] text-slate-400 truncate">admin@orderpilot.pk</p>
            </div>
          </div>
          <ChevronDown className="w-3.5 h-3.5 text-slate-400 shrink-0" />
        </div>

        {/* Profile Dropdown */}
        {profileDropdownOpen && (
          <div className="absolute bottom-16 left-3 right-3 bg-brand-navy-light border border-white/10 rounded-xl p-2 shadow-xl space-y-1 z-50">
            <button
              onClick={() => {
                setProfileDropdownOpen(false);
                navigate('/admin/settings');
              }}
              className="w-full text-left px-3 py-1.5 rounded-lg text-xs font-medium text-slate-200 hover:bg-white/10 flex items-center gap-2"
            >
              <Settings className="w-3.5 h-3.5 text-slate-400" />
              Platform Settings
            </button>
            <div className="h-px bg-white/10 my-1" />
            <button
              onClick={handleLogout}
              className="w-full text-left px-3 py-1.5 rounded-lg text-xs font-medium text-rose-400 hover:bg-rose-500/10 flex items-center gap-2"
            >
              <LogOut className="w-3.5 h-3.5 text-rose-400" />
              Log Out
            </button>
          </div>
        )}
      </div>
    </aside>
  );
}
