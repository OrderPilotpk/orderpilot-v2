import { useWhatsAppInPlan } from '../../hooks/useFeatureLock';
import { useState } from 'react';
import { BusinessLogoImage } from '../shared/BusinessLogoImage';
import { ConfirmModal } from '../ui/confirm-modal';
import { NavLink, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  Users,
  Brain,
  Settings,
  Store,
  X,
  LogOut,
  ShieldAlert,
  Lock,
  PanelLeftClose,
  PanelLeftOpen,
} from 'lucide-react';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { billingNavLabel } from '../../lib/monthlyShell';
import { useUIStore } from '../../store/ui.store';
import { useNotificationStore } from '../../store/notification.store';
import { getVerticalConfig } from '../../verticals/registry';
import { cn } from '../../lib/utils';
import { authApi } from '../../api/auth.api';
import { PREMIUM_FEATURE_BY_PATH, premiumLockFor } from '../../lib/premiumAccess';
import { roleLabel } from '../../lib/roleAccess';
import { navIconMap as iconMap } from './navConfig';
import { useInbox } from '../../hooks/useInbox';
import { customerReplied } from '../../features/alerts/alertState';

export function Sidebar() {
  const navigate = useNavigate();
  const [confirmSignOutOpen, setConfirmSignOutOpen] = useState(false);
  const { currentWorkspace, currentUser, clearAuth, businesses } = useWorkspaceStore();
  // The role comes from the membership of the business that is open, so an operator never sees "Owner".
  const openBusinessRole = businesses.find((b) => b.id === currentWorkspace.id)?.role;
  const { sidebarOpen, setSidebarOpen, sidebarCollapsed, toggleSidebarCollapsed } = useUIStore();
  const unreadOrderCount = useNotificationStore(
    (s) =>
      s.notifications.filter(
        (n) => !n.read && (n.type === 'order_received' || n.type === 'payment_verification'),
      ).length,
  );
  // Customers who wrote back in a chat the team took over and nobody has read yet: shown as a number on WhatsApp, like WhatsApp itself.
  const { conversations } = useInbox({ polling: true, perPage: 50, pollInBackground: true });
  const repliedChats = (conversations as any[]).filter(customerReplied).length;
  const config = getVerticalConfig(currentWorkspace.vertical);
  const access = useWorkspaceStore(selectCurrentAccess);
  const navLabel = (item: { label: string; href: string }) => billingNavLabel(item.label, item.href, access);
  // Entries of paid modules (Table & QR, Website) stay visible in their own section; a lock marks the ones the plan does not include.
  const moduleLock = (href: string, isActive: boolean) => {
    const feature = PREMIUM_FEATURE_BY_PATH[href];
    if (!feature || premiumLockFor(feature, currentWorkspace.features, Boolean(currentUser?.is_superadmin), currentWorkspace.entitlements) === null) return null;
    return <Lock aria-label="Locked" data-testid={`lock-${href.slice(1)}`} className={cn('w-3.5 h-3.5 shrink-0 stroke-[1.75]', sidebarCollapsed && 'lg:hidden', isActive ? 'text-ink-muted' : 'text-ink-subtle')} />;
  };
  const waInPlan = useWhatsAppInPlan();   // no WhatsApp in the plan: no connection status anywhere
  const waConnected = Boolean(currentWorkspace.whatsappConnected);
  const waDotClass = waConnected ? 'bg-success' : 'bg-danger';
  const waStatusTitle = waConnected ? 'WhatsApp connected' : 'WhatsApp disconnected';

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
    <>
      {/* Mobile Backdrop */}
      {sidebarOpen && (
        <div
          className="fixed inset-0 z-40 bg-ink/40 lg:hidden"
          onClick={() => setSidebarOpen(false)}
        />
      )}

      <aside
        className={cn(
          'fixed top-0 bottom-0 left-0 z-50 w-64 bg-paper border-r border-line flex flex-col justify-between transition-all duration-200 ease-in-out select-none',
          sidebarCollapsed && 'lg:w-16',
          sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'
        )}
      >
        <div className="flex flex-col flex-1 min-h-0">
          {/* Brand & Workspace Top Header */}
          <div className={cn('h-14 px-4 flex items-center justify-between border-b border-line shrink-0', sidebarCollapsed && 'lg:justify-center lg:px-2')}>
            <div className={cn('flex items-center gap-2.5 min-w-0 flex-1', sidebarCollapsed && 'lg:hidden')}>
              <BusinessLogoImage
                src={currentWorkspace.logoUrl}
                alt={currentWorkspace.name}
                className="h-9 w-9 shrink-0 rounded-lg border border-line object-cover"
                fallback={
                  <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-line bg-accent-soft text-accent">
                    <Store className="w-4 h-4 stroke-[2]" />
                  </div>
                }
              />
              <div className="min-w-0 flex-1">
                <p className="font-bold text-sm text-ink truncate leading-tight tracking-tight">
                  {currentWorkspace.name}
                </p>
                <div className="flex items-center gap-1.5 mt-0.5">
                  <span className="w-1.5 h-1.5 rounded-full bg-accent shrink-0" />
                  <span className="truncate text-xs font-medium text-accent-strong leading-none">
                    {config.badge}
                  </span>
                </div>
              </div>
            </div>
            <button
              type="button"
              onClick={toggleSidebarCollapsed}
              title={sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
              aria-label={sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
              className="hidden lg:inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-ink-subtle transition-colors hover:bg-counter hover:text-ink"
            >
              {sidebarCollapsed ? <PanelLeftOpen className="h-4 w-4" /> : <PanelLeftClose className="h-4 w-4" />}
            </button>
            <button
              className="ml-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-subtle transition-colors hover:bg-counter hover:text-ink lg:hidden"
              onClick={() => setSidebarOpen(false)}
              title="Close Sidebar"
            >
              <X className="w-5 h-5" />
            </button>
          </div>

          {/* Navigation Links */}
          <div className={cn('flex-1 overflow-y-auto px-3.5 py-4 space-y-6', sidebarCollapsed && 'lg:px-2 lg:py-2 lg:space-y-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden')}>
            {/* Store Owner Navigation */}
            <>
              {/* Group 1: Operations */}
              <div className={cn('space-y-1', sidebarCollapsed && 'lg:space-y-0')}>
                <p className={cn('px-3 text-xs font-semibold text-ink-muted mb-1.5', sidebarCollapsed && 'lg:sr-only')}>
                  Operations
                </p>
                <div className={cn('space-y-0.5', sidebarCollapsed && 'lg:space-y-1')}>
                  {config.navItems
                    .filter((item) => item.section === 'operations')
                    .map((item) => {
                      const Icon = iconMap[item.icon] || LayoutDashboard;
                      return (
                        <NavLink
                          key={item.href}
                          to={item.href}
                          end={item.href === '/dashboard'}
                          title={sidebarCollapsed ? navLabel(item) : undefined}
                          onClick={() => setSidebarOpen(false)}
                          className={({ isActive }) =>
                            cn(
                              'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                              sidebarCollapsed && 'lg:justify-center lg:px-0 lg:min-h-9 lg:py-0',
                              isActive
                                ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                : 'text-ink-muted hover:bg-counter hover:text-ink'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <>
                              <div className={cn('relative flex items-center gap-3', sidebarCollapsed && 'lg:gap-0')}>
                                <span className="relative inline-flex shrink-0">
                                  <Icon
                                    className={cn(
                                      'h-5 w-5 shrink-0 stroke-[1.75] transition-colors',
                                      isActive ? 'text-accent' : 'text-ink-subtle group-hover:text-ink-muted'
                                    )}
                                  />
                                  {sidebarCollapsed && item.href === '/orders' && unreadOrderCount > 0 && (
                                    <span className="hidden lg:block absolute -top-0.5 -right-0.5 h-2 w-2 rounded-full bg-accent ring-2 ring-paper" aria-hidden="true" />
                                  )}
                                  {sidebarCollapsed && item.href === '/inbox' && (
                                    <span className={cn('hidden lg:block absolute -top-0.5 -right-0.5 h-2 w-2 rounded-full ring-2 ring-paper', waDotClass)} aria-hidden="true" />
                                  )}
                                </span>
                                <span className={cn(sidebarCollapsed && 'lg:sr-only')}>{navLabel(item)}</span>
                                {moduleLock(item.href, isActive)}
                              </div>
                              {item.href === '/orders' && unreadOrderCount > 0 && (
                                <span
                                  className={cn(
                                    'flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1.5 text-[10px] font-bold leading-none tabular-nums text-white',
                                    sidebarCollapsed && 'lg:hidden'
                                  )}
                                  aria-label={`${unreadOrderCount} unread order notifications`}
                                >
                                  {unreadOrderCount > 99 ? '99+' : unreadOrderCount}
                                </span>
                              )}
                            </>
                          )}
                        </NavLink>
                      );
                    })}
                </div>
              </div>

              {/* Group 2: Customers & Comms */}
              <div className={cn('space-y-1', sidebarCollapsed && 'lg:space-y-0')}>
                <p className={cn('px-3 text-xs font-semibold text-ink-muted mb-1.5', sidebarCollapsed && 'lg:sr-only')}>
                  Customers & Comms
                </p>
                <div className={cn('space-y-0.5', sidebarCollapsed && 'lg:space-y-1')}>
                  {config.navItems
                    .filter((item) => item.section === 'customers')
                    .map((item) => {
                      const Icon = iconMap[item.icon] || Users;
                      return (
                        <NavLink
                          key={item.href}
                          to={item.href}
                          title={sidebarCollapsed ? navLabel(item) : undefined}
                          onClick={() => setSidebarOpen(false)}
                          className={({ isActive }) =>
                            cn(
                              'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                              sidebarCollapsed && 'lg:justify-center lg:px-0 lg:min-h-9 lg:py-0',
                              isActive
                                ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                : 'text-ink-muted hover:bg-counter hover:text-ink'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <>
                              <div className={cn('flex items-center gap-3', sidebarCollapsed && 'lg:gap-0')}>
                                <span className="relative inline-flex shrink-0">
                                  <Icon
                                    className={cn(
                                      'h-5 w-5 shrink-0 stroke-[1.75] transition-colors',
                                      isActive ? 'text-accent' : 'text-ink-subtle group-hover:text-ink-muted'
                                    )}
                                  />
                                  {sidebarCollapsed && item.href === '/inbox' && (
                                    <span className={cn('hidden lg:block absolute -top-0.5 -right-0.5 h-2 w-2 rounded-full ring-2 ring-paper', waDotClass)} aria-hidden="true" />
                                  )}
                                </span>
                                <span className={cn(sidebarCollapsed && 'lg:sr-only')}>{navLabel(item)}</span>
                                {moduleLock(item.href, isActive)}
                              </div>
                              {item.href === '/inbox' && repliedChats > 0 && (
                                <span
                                  className={cn(
                                    'flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1.5 text-[10px] font-bold leading-none tabular-nums text-white',
                                    sidebarCollapsed && 'lg:hidden'
                                  )}
                                  aria-label={`${repliedChats} ${repliedChats === 1 ? 'customer has' : 'customers have'} replied in a chat you took over`}
                                >
                                  {repliedChats > 99 ? '99+' : repliedChats}
                                </span>
                              )}
                              {item.href === '/inbox' && waInPlan && repliedChats === 0 && (
                                <span
                                  className={cn(
                                    'h-2 w-2 shrink-0 rounded-full',
                                    waDotClass,
                                    sidebarCollapsed && 'lg:hidden'
                                  )}
                                  title={waStatusTitle}
                                  aria-label={waStatusTitle}
                                />
                              )}
                            </>
                          )}
                        </NavLink>
                      );
                    })}
                </div>
              </div>

              {/* Group 3: Growth & Intelligence */}
              <div className={cn('space-y-1', sidebarCollapsed && 'lg:space-y-0')}>
                <p className={cn('px-3 text-xs font-semibold text-ink-muted mb-1.5', sidebarCollapsed && 'lg:sr-only')}>
                  Growth & Intelligence
                </p>
                <div className={cn('space-y-0.5', sidebarCollapsed && 'lg:space-y-1')}>
                  {config.navItems
                    .filter((item) => item.section === 'growth' || item.section === 'ai')
                    .map((item) => {
                      const Icon = iconMap[item.icon] || Brain;
                      // Premium entries stay visible; a small lock marks the ones that are not available right now.
                      const premiumFeature = PREMIUM_FEATURE_BY_PATH[item.href];
                      const locked = premiumFeature
                        ? premiumLockFor(premiumFeature, currentWorkspace.features, Boolean(currentUser?.is_superadmin), currentWorkspace.entitlements) !== null
                        : false;
                      return (
                        <NavLink
                          key={item.href}
                          to={item.href}
                          title={sidebarCollapsed ? navLabel(item) : undefined}
                          onClick={() => setSidebarOpen(false)}
                          className={({ isActive }) =>
                            cn(
                              'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                              sidebarCollapsed && 'lg:justify-center lg:px-0 lg:min-h-9 lg:py-0',
                              isActive
                                ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                : 'text-ink-muted hover:bg-counter hover:text-ink'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <div className={cn('flex items-center gap-3', sidebarCollapsed && 'lg:gap-0')}>
                              <Icon
                                className={cn(
                                  'h-5 w-5 shrink-0 stroke-[1.75] transition-colors',
                                  isActive ? 'text-accent' : 'text-ink-subtle group-hover:text-ink-muted'
                                )}
                              />
                              <span className={cn(sidebarCollapsed && 'lg:sr-only')}>{navLabel(item)}</span>
                              {locked && <Lock aria-label="Locked" data-testid={`lock-${item.href.slice(1)}`} className={cn('w-3.5 h-3.5 shrink-0 stroke-[1.75]', sidebarCollapsed && 'lg:hidden', isActive ? 'text-ink-muted' : 'text-ink-subtle')} />}
                            </div>
                          )}
                        </NavLink>
                      );
                    })}
                </div>
              </div>

              {/* Group 4: System */}
              <div className={cn('space-y-1', sidebarCollapsed && 'lg:space-y-0')}>
                <p className={cn('px-3 text-xs font-semibold text-ink-muted mb-1.5', sidebarCollapsed && 'lg:sr-only')}>
                  System
                </p>
                <div className={cn('space-y-0.5', sidebarCollapsed && 'lg:space-y-1')}>
                  {config.navItems
                    .filter((item) => item.section === 'system' && (!item.roles || item.roles.includes(String(currentUser?.role || '').toLowerCase())))
                    .map((item) => {
                      const Icon = iconMap[item.icon] || Settings;
                      return (
                        <NavLink
                          key={item.href}
                          to={item.href}
                          title={sidebarCollapsed ? navLabel(item) : undefined}
                          onClick={() => setSidebarOpen(false)}
                          className={({ isActive }) =>
                            cn(
                              'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                              sidebarCollapsed && 'lg:justify-center lg:px-0 lg:min-h-9 lg:py-0',
                              isActive
                                ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                : 'text-ink-muted hover:bg-counter hover:text-ink'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <div className={cn('flex items-center gap-3', sidebarCollapsed && 'lg:gap-0')}>
                              <Icon
                                className={cn(
                                  'h-5 w-5 shrink-0 stroke-[1.75] transition-colors',
                                  isActive ? 'text-accent' : 'text-ink-subtle group-hover:text-ink-muted'
                                )}
                              />
                              <span className={cn(sidebarCollapsed && 'lg:sr-only')}>{navLabel(item)}</span>
                              {moduleLock(item.href, isActive)}
                            </div>
                          )}
                        </NavLink>
                      );
                    })}
                </div>
              </div>
            </>
          </div>
        </div>

        {/* Super Admin Switcher at Bottom of Store Sidebar */}
        {currentUser?.is_superadmin && (
          <div className={cn('px-3.5 pt-2 shrink-0 bg-paper border-t border-line', sidebarCollapsed && 'lg:px-2')}>
            <NavLink
              to="/admin"
              title={sidebarCollapsed ? 'Switch to Super Admin' : undefined}
              onClick={() => setSidebarOpen(false)}
              className={cn('flex min-h-11 items-center gap-2.5 rounded-lg border border-line-strong px-3 py-2 text-sm font-semibold text-ink transition-colors hover:bg-counter', sidebarCollapsed && 'lg:justify-center lg:px-0')}
            >
              <ShieldAlert className="h-4 w-4 text-ink-muted shrink-0" />
              <span className={cn(sidebarCollapsed && 'lg:sr-only')}>Switch to Super Admin</span>
            </NavLink>
          </div>
        )}

        {/* User Profile Card — exact same h-14 (56px) height as Top Brand Header */}
        <div className={cn('h-14 px-4 border-t border-line shrink-0 bg-paper flex items-center', sidebarCollapsed && 'lg:justify-center lg:px-2')}>
          <div className={cn('flex w-full items-center justify-between gap-2', sidebarCollapsed && 'lg:w-auto lg:justify-center')}>
            <div className={cn('flex items-center gap-2.5 min-w-0', sidebarCollapsed && 'lg:hidden')}>
              <div className="relative shrink-0">
                <div className="flex h-9 w-9 items-center justify-center rounded-full bg-ink text-xs font-semibold text-white">
                  {currentUser.name
                    .split(' ')
                    .map((n) => n[0])
                    .slice(0, 2)
                    .join('')}
                </div>
                <span className="absolute bottom-0 right-0 w-2.5 h-2.5 rounded-full bg-accent ring-2 ring-paper" />
              </div>
              <div className="min-w-0">
                <p className="truncate text-sm font-semibold text-ink leading-tight">
                  {currentUser.name}
                </p>
                <p className="mt-0.5 truncate text-xs font-medium text-ink-muted leading-none">
                  {roleLabel(openBusinessRole ?? currentUser?.role, Boolean(currentUser?.is_superadmin))} • Online
                </p>
              </div>
            </div>

            <button
              type="button"
              onClick={() => setConfirmSignOutOpen(true)}
              title="Log out"
              aria-label="Log out"
              className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-muted transition-colors hover:bg-counter hover:text-ink lg:h-9 lg:w-9"
            >
              <LogOut className="h-5 w-5 stroke-[1.75]" />
            </button>
          </div>
        </div>
      </aside>

      <ConfirmModal
        isOpen={confirmSignOutOpen}
        onClose={() => setConfirmSignOutOpen(false)}
        onConfirm={async () => {
          setConfirmSignOutOpen(false);
          await handleLogout();
        }}
        title="Sign out?"
        description="You'll need to sign back in to reach your dashboard."
        confirmText="Sign out"
        cancelText="Cancel"
        variant="primary"
        icon={null}
        hideCloseButton
      />
    </>
  );
}
