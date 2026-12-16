import { useState } from 'react';
import { NavLink, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  Building2,
  Users,
  WalletCards,
  MessageSquare,
  Cpu,
  History,
  Mail,
  Settings,
  LogOut,
  ChevronDown,
  AlertTriangle,
} from 'lucide-react';
import { cn } from '../../../lib/utils';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { authApi } from '../../../api/auth.api';
import { useAdminNotifications } from '../../../hooks/useAdminNotifications';
import { BrandLogo } from '../../../components/shared/BrandLogo';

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
    /** Where the link goes while the badge is showing (for example straight to the waiting top-ups). */
    badgeTo?: string;
  }[];
}

/**
 * SuperAdmin navigation. The same calm surface as the owner sidebar: ink on paper, the current page marked by an accent bar,
 * sentence-case group names, 44px rows. A badge only appears when something real is waiting.
 */
export function AdminSidebar({ onNavClick, className }: AdminSidebarProps) {
  const navigate = useNavigate();
  const { currentUser, clearAuth } = useWorkspaceStore();
  const [profileOpen, setProfileOpen] = useState(false);
  const { pendingWalletTopUpCount, pendingSubscriptionPaymentCount, pendingUpgradeRequestCount, openIssueCount } = useAdminNotifications();
  const financeWaiting = pendingWalletTopUpCount + pendingSubscriptionPaymentCount + pendingUpgradeRequestCount;
  // The link goes straight to whatever is waiting: top-ups first (as before), otherwise the plan upgrade requests.
  const financeTo = pendingWalletTopUpCount > 0 ? '/admin/finance?section=wallets' : pendingSubscriptionPaymentCount > 0 ? '/admin/finance?section=subscriptions' : '/admin/finance?section=subscriptions&view=upgrades';

  const navSections: NavSection[] = [
    {
      items: [
        { to: '/admin', label: 'Dashboard', icon: LayoutDashboard, end: true },
      ],
    },
    {
      title: 'Management',
      items: [
        { to: '/admin/businesses', label: 'Businesses', icon: Building2 },
        { to: '/admin/users', label: 'Users', icon: Users },
      ],
    },
    {
      title: 'Platform',
      items: [
        {
          to: '/admin/finance', label: 'Finance', icon: WalletCards,
          // Wallet top-ups waiting for verification: the number shows here, and the link then opens them directly.
          badge: financeWaiting > 0 ? String(financeWaiting > 99 ? '99+' : financeWaiting) : undefined,
          badgeTo: financeTo,
        },
        {
          to: '/admin/issues', label: 'Business issues', icon: AlertTriangle,
          badge: openIssueCount > 0 ? String(openIssueCount > 99 ? '99+' : openIssueCount) : undefined,
        },
        { to: '/admin/whatsapp', label: 'WhatsApp', icon: MessageSquare },
        { to: '/admin/ai-monitoring', label: 'AI Monitoring', icon: Cpu },
      ],
    },
    {
      title: 'Audit',
      items: [
        { to: '/admin/activity', label: 'Activity logs', icon: History },
        { to: '/admin/email-log', label: 'Email log', icon: Mail },
      ],
    },
    {
      title: 'System',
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

  const name = currentUser?.name || 'Super Admin';
  const email = currentUser?.email || '';
  const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('') || 'SA';

  return (
    <aside
      className={cn('w-64 bg-paper text-ink flex flex-col h-full border-r border-line shrink-0 select-none', className)}
      aria-label="SuperAdmin navigation"
    >
      <div className="h-16 px-4 flex items-center gap-2.5 border-b border-line shrink-0">
        <BrandLogo className="h-8 w-auto" />
        <span className="text-xs font-medium text-ink-muted">Super admin</span>
      </div>

      <nav className="flex-1 overflow-y-auto px-3 py-4 space-y-5">
        {navSections.map((section, sIdx) => (
          <div key={sIdx} className="space-y-1">
            {section.title && <p className="px-3 mb-1.5 text-xs font-semibold text-ink-muted">{section.title}</p>}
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
                      'flex min-h-11 items-center justify-between rounded-lg px-3 py-2 text-sm font-medium transition-colors',
                      isActive
                        ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                        : 'text-ink-muted hover:bg-counter hover:text-ink',
                    )
                  }
                >
                  {({ isActive }) => (
                    <>
                      <span className="flex items-center gap-3">
                        <Icon className={cn('h-5 w-5 shrink-0', isActive ? 'text-accent' : 'text-ink-subtle')} aria-hidden="true" />
                        <span>{item.label}</span>
                      </span>
                      {item.badge && (
                        <span
                          aria-label={`${item.badge} waiting`}
                          className="min-w-6 rounded-full bg-warning px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums text-white"
                        >
                          {item.badge}
                        </span>
                      )}
                    </>
                  )}
                </NavLink>
              );
            })}
          </div>
        ))}
      </nav>

      <div className="relative border-t border-line p-3">
        <button
          type="button"
          onClick={() => setProfileOpen((open) => !open)}
          aria-expanded={profileOpen}
          className="flex min-h-11 w-full items-center justify-between gap-2 rounded-lg p-2 text-left hover:bg-counter"
        >
          <span className="flex min-w-0 items-center gap-2.5">
            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-ink text-xs font-semibold text-white">{initials}</span>
            <span className="min-w-0">
              <span className="block truncate text-sm font-semibold text-ink">{name}</span>
              {email && <span className="block truncate text-xs text-ink-muted">{email}</span>}
            </span>
          </span>
          <ChevronDown className="h-4 w-4 shrink-0 text-ink-subtle" aria-hidden="true" />
        </button>

        {profileOpen && (
          <div className="absolute bottom-16 left-3 right-3 z-50 space-y-1 rounded-xl border border-line bg-paper p-1.5 shadow-raised">
            <button
              type="button"
              onClick={() => {
                setProfileOpen(false);
                navigate('/admin/settings');
              }}
              className="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm text-ink hover:bg-counter"
            >
              <Settings className="h-4 w-4 text-ink-subtle" aria-hidden="true" />
              Platform settings
            </button>
            <button
              type="button"
              onClick={handleLogout}
              className="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm text-danger hover:bg-danger-soft"
            >
              <LogOut className="h-4 w-4" aria-hidden="true" />
              Log out
            </button>
          </div>
        )}
      </div>
    </aside>
  );
}
