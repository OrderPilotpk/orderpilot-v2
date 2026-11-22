import { BusinessLogoImage } from '../shared/BusinessLogoImage';
import { NavLink, useLocation, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  ShoppingBag,
  UtensilsCrossed,
  Users,
  MessageSquare,
  Megaphone,
  BarChart3,
  Brain,
  Settings,
  Wallet,
  Store,
  X,
  CalendarDays,
  Scissors,
  Package,
  Tag,
  LogOut,
  ShieldAlert,
  Building2,
  Radio,
  Cpu,
  ChefHat,
  Lock,
} from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useUIStore } from '../../store/ui.store';
import { getVerticalConfig } from '../../verticals/registry';
import { cn } from '../../lib/utils';
import { authApi } from '../../api/auth.api';
import { PREMIUM_FEATURE_BY_PATH, premiumLockFor } from '../../lib/premiumAccess';

const iconMap: Record<string, any> = {
  LayoutDashboard,
  ShoppingBag,
  UtensilsCrossed,
  ChefHat,
  Users,
  MessageSquare,
  Megaphone,
  BarChart3,
  Brain,
  Settings,
  Wallet,
  CalendarDays,
  Scissors,
  Package,
  Tag,
};

export function Sidebar() {
  const navigate = useNavigate();
  const location = useLocation();
  const { currentWorkspace, currentUser, clearAuth } = useWorkspaceStore();
  const { sidebarOpen, setSidebarOpen } = useUIStore();
  const config = getVerticalConfig(currentWorkspace.vertical);

  const isSuperAdminRoute = location.pathname.startsWith('/superadmin');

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
          'fixed top-0 bottom-0 left-0 z-50 w-64 bg-paper border-r border-line flex flex-col justify-between transition-transform duration-200 ease-in-out select-none',
          sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'
        )}
      >
        <div className="flex flex-col flex-1 min-h-0">
          {/* Brand & Workspace Top Header */}
          {isSuperAdminRoute ? (
            <>
              <div className="h-16 px-4 flex items-center justify-between border-b border-line shrink-0">
                <div className="flex items-center gap-2.5">
                  <img
                    src="/brand/logo.png"
                    alt="OrderPilot"
                    className="h-8 w-auto object-contain"
                  />
                  <div>
                    <span className="font-bold text-base tracking-tight text-ink block leading-none">
                      OrderPilot
                    </span>
                    <span className="text-[11px] font-medium text-ink-subtle mt-0.5 block">
                      Super Admin Mode
                    </span>
                  </div>
                </div>
                <button
                  className="flex h-11 w-11 items-center justify-center rounded-lg text-ink-subtle hover:bg-counter lg:hidden"
                  onClick={() => setSidebarOpen(false)}
                >
                  <X className="w-5 h-5" />
                </button>
              </div>

              {/* Super Admin Mode Header Badge */}
              <div className="p-3 shrink-0">
                <div className="flex w-full items-center justify-between rounded-lg border border-line bg-counter p-2.5">
                  <div className="flex items-center gap-2.5 min-w-0">
                    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-ink text-white">
                      <ShieldAlert className="h-5 w-5" />
                    </div>
                    <div className="min-w-0">
                      <p className="text-xs font-bold text-ink truncate leading-tight">
                        Control Tower
                      </p>
                      <p className="mt-0.5 truncate text-xs font-medium text-ink-muted leading-tight">
                        Platform Superadmin
                      </p>
                    </div>
                  </div>
                </div>
              </div>
            </>
          ) : (
            <div className="h-20 px-4 flex items-center justify-between border-b border-line shrink-0">
              <div className="flex items-center gap-3 min-w-0 flex-1">
                <BusinessLogoImage
                  src={currentWorkspace.logoUrl}
                  alt={currentWorkspace.name}
                  className="h-10 w-10 shrink-0 rounded-lg border border-line object-cover"
                  fallback={
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-line bg-accent-soft text-accent">
                      <Store className="w-5 h-5 stroke-[2]" />
                    </div>
                  }
                />
                <div className="min-w-0 flex-1">
                  <p className="font-bold text-sm text-ink truncate leading-snug tracking-tight">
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
                className="ml-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-subtle transition-colors hover:bg-counter hover:text-ink lg:hidden"
                onClick={() => setSidebarOpen(false)}
                title="Close Sidebar"
              >
                <X className="w-5 h-5" />
              </button>
            </div>
          )}

          {/* Navigation Links */}
          <div className="flex-1 overflow-y-auto px-3.5 py-4 space-y-6">
            {isSuperAdminRoute ? (
              /* Dedicated Super Admin Mode Navigation */
              <div className="space-y-4">
                <div className="space-y-1">
                  <p className="px-3 text-xs font-semibold text-ink-muted mb-2">
                    Super Admin Controls
                  </p>
                  <div className="space-y-1">
                    {[
                      { href: '/superadmin', label: 'Platform Overview', icon: ShieldAlert, exact: true },
                      { href: '/superadmin/tenants', label: 'Tenant Stores', icon: Building2 },
                      { href: '/superadmin/gateway', label: 'WhatsApp Gateway', icon: Radio },
                      { href: '/superadmin/ai', label: 'AI Engine & Quotas', icon: Cpu },
                    ].map((item) => {
                      const Icon = item.icon;
                      return (
                        <NavLink
                          key={item.href}
                          to={item.href}
                          end={item.exact}
                          onClick={() => setSidebarOpen(false)}
                          className={({ isActive }) =>
                            cn(
                              'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                              isActive
                                ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                : 'text-ink-muted hover:bg-counter hover:text-ink'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <div className="flex items-center gap-3">
                              <Icon
                                className={cn(
                                  'h-5 w-5 shrink-0 transition-colors',
                                  isActive ? 'text-accent' : 'text-ink-subtle'
                                )}
                              />
                              <span>{item.label}</span>
                            </div>
                          )}
                        </NavLink>
                      );
                    })}
                  </div>
                </div>

                <div className="pt-3 border-t border-line space-y-1">
                  <p className="px-3 text-xs font-semibold text-ink-muted mb-2">
                    Store View
                  </p>
                  <NavLink
                    to="/dashboard"
                    onClick={() => setSidebarOpen(false)}
                    className="flex min-h-11 items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-ink transition-colors hover:bg-counter"
                  >
                    <Store className="h-5 w-5 text-accent" />
                    <span>Switch to Store Workspace</span>
                  </NavLink>
                </div>
              </div>
            ) : (

              /* Store Owner Navigation */
              <>
                {/* Group 1: Operations */}
                <div className="space-y-1">
                  <p className="px-3 text-xs font-semibold text-ink-muted mb-1.5">
                    Operations
                  </p>
                  <div className="space-y-0.5">
                    {config.navItems
                      .filter((item) => item.section === 'operations')
                      .map((item) => {
                        const Icon = iconMap[item.icon] || LayoutDashboard;
                        return (
                          <NavLink
                            key={item.href}
                            to={item.href}
                            end={item.href === '/dashboard'}
                            onClick={() => setSidebarOpen(false)}
                            className={({ isActive }) =>
                              cn(
                                'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                  : 'text-ink-muted hover:bg-counter hover:text-ink'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <>
                                <div className="flex items-center gap-3">
                                  <Icon
                                    className={cn(
                                      'h-5 w-5 shrink-0 transition-colors',
                                      isActive ? 'text-accent stroke-[2]' : 'text-ink-subtle group-hover:text-ink-muted stroke-[1.75]'
                                    )}
                                  />
                                  <span>{item.label}</span>
                                </div>
                                {item.badge === 'Live' && !isActive && (
                                  <span className="rounded-full bg-counter px-2 py-0.5 text-xs font-semibold text-ink-muted">
                                    Live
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
                <div className="space-y-1">
                  <p className="px-3 text-xs font-semibold text-ink-muted mb-1.5">
                    Customers & Comms
                  </p>
                  <div className="space-y-0.5">
                    {config.navItems
                      .filter((item) => item.section === 'customers')
                      .map((item) => {
                        const Icon = iconMap[item.icon] || Users;
                        return (
                          <NavLink
                            key={item.href}
                            to={item.href}
                            onClick={() => setSidebarOpen(false)}
                            className={({ isActive }) =>
                              cn(
                                'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                  : 'text-ink-muted hover:bg-counter hover:text-ink'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <>
                                <div className="flex items-center gap-3">
                                  <Icon
                                    className={cn(
                                      'h-5 w-5 shrink-0 transition-colors',
                                      isActive ? 'text-accent stroke-[2]' : 'text-ink-subtle group-hover:text-ink-muted stroke-[1.75]'
                                    )}
                                  />
                                  <span>{item.label}</span>
                                </div>
                                {item.label === 'WhatsApp' && (
                                  <div className="flex items-center gap-1.5">
                                    <span
                                      className={cn(
                                        'w-1.5 h-1.5 rounded-full',
                                        isActive ? 'bg-accent' : 'bg-accent'
                                      )}
                                    />
                                    <span
                                      className={cn(
                                        'text-[10px] font-semibold px-2 py-0.5 rounded-full',
                                        isActive
                                          ? 'bg-paper/20 text-white'
                                          : 'bg-accent-soft text-accent-strong border border-line'
                                      )}
                                    >
                                      12
                                    </span>
                                  </div>
                                )}
                              </>
                            )}
                          </NavLink>
                        );
                      })}
                  </div>
                </div>

                {/* Group 3: Growth & Intelligence */}
                <div className="space-y-1">
                  <p className="px-3 text-xs font-semibold text-ink-muted mb-1.5">
                    Growth & Intelligence
                  </p>
                  <div className="space-y-0.5">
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
                            onClick={() => setSidebarOpen(false)}
                            className={({ isActive }) =>
                              cn(
                                'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                  : 'text-ink-muted hover:bg-counter hover:text-ink'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <div className="flex items-center gap-3">
                                <Icon
                                  className={cn(
                                    'h-5 w-5 shrink-0 transition-colors',
                                    isActive ? 'text-accent stroke-[2]' : 'text-ink-subtle group-hover:text-ink-muted stroke-[1.75]'
                                  )}
                                />
                                <span>{item.label}</span>
                                {locked && <Lock aria-label="Locked" data-testid={`lock-${item.href.slice(1)}`} className={cn('w-3.5 h-3.5 shrink-0', isActive ? 'text-white/80' : 'text-ink-subtle')} />}
                              </div>
                            )}
                          </NavLink>
                        );
                      })}
                  </div>
                </div>

                {/* Group 4: System */}
                <div className="space-y-1">
                  <p className="px-3 text-xs font-semibold text-ink-muted mb-1.5">
                    System
                  </p>
                  <div className="space-y-0.5">
                    {config.navItems
                      .filter((item) => item.section === 'system' && (!item.roles || item.roles.includes(String(currentUser?.role || '').toLowerCase())))
                      .map((item) => {
                        const Icon = iconMap[item.icon] || Settings;
                        return (
                          <NavLink
                            key={item.href}
                            to={item.href}
                            onClick={() => setSidebarOpen(false)}
                            className={({ isActive }) =>
                              cn(
                                'group flex items-center justify-between min-h-11 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-accent-soft font-semibold text-ink shadow-[inset_3px_0_0_var(--accent)]'
                                  : 'text-ink-muted hover:bg-counter hover:text-ink'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <div className="flex items-center gap-3">
                                <Icon
                                  className={cn(
                                    'h-5 w-5 shrink-0 transition-colors',
                                    isActive ? 'text-accent stroke-[2]' : 'text-ink-subtle group-hover:text-ink-muted stroke-[1.75]'
                                  )}
                                />
                                <span>{item.label}</span>
                              </div>
                            )}
                          </NavLink>
                        );
                      })}
                  </div>
                </div>
              </>
            )}
          </div>
        </div>

        {/* Super Admin Switcher at Bottom of Store Sidebar */}
        {!isSuperAdminRoute && currentUser?.is_superadmin && (
          <div className="px-3.5 pt-2 shrink-0 bg-paper border-t border-line">
            <NavLink
              to="/admin"
              onClick={() => setSidebarOpen(false)}
              className="flex min-h-11 items-center gap-2.5 rounded-lg border border-line-strong px-3 py-2 text-sm font-semibold text-ink transition-colors hover:bg-counter"
            >
              <ShieldAlert className="h-4 w-4 text-ink-muted" />
              <span>Switch to Super Admin</span>
            </NavLink>
          </div>
        )}

        {/* User Profile Card */}
        <div className="p-3.5 border-t border-line shrink-0 bg-paper">
          <div className="flex items-center justify-between p-1 rounded-xl">
            <div className="flex items-center gap-3 min-w-0">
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
                <p className="truncate text-sm font-semibold text-ink leading-snug">
                  {currentUser.name}
                </p>
                <p className="mt-0.5 truncate text-xs font-medium text-ink-muted leading-snug">
                  {currentUser?.is_superadmin ? 'Superadmin • Online' : 'Owner • Online'}
                </p>
              </div>
            </div>

            <button
              type="button"
              onClick={handleLogout}
              title="Log out"
              className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-muted transition-colors hover:bg-counter hover:text-ink"
            >
              <LogOut className="h-5 w-5 stroke-[1.75]" />
            </button>
          </div>
        </div>
      </aside>
    </>
  );
}
