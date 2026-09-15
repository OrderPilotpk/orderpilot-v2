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
} from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useUIStore } from '../../store/ui.store';
import { getVerticalConfig } from '../../verticals/registry';
import { cn } from '../../lib/utils';
import { authApi } from '../../api/auth.api';

const iconMap: Record<string, any> = {
  LayoutDashboard,
  ShoppingBag,
  UtensilsCrossed,
  Users,
  MessageSquare,
  Megaphone,
  BarChart3,
  Brain,
  Settings,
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
    await authApi.logout();
    clearAuth();
    navigate('/login', { replace: true });
  };

  return (
    <>
      {/* Mobile Backdrop */}
      {sidebarOpen && (
        <div
          className="fixed inset-0 z-40 bg-brand-navy/50 backdrop-blur-sm lg:hidden"
          onClick={() => setSidebarOpen(false)}
        />
      )}

      <aside
        className={cn(
          'fixed top-0 bottom-0 left-0 z-50 w-64 bg-white border-r border-brand-border flex flex-col justify-between transition-transform duration-200 ease-in-out select-none',
          sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'
        )}
      >
        <div className="flex flex-col flex-1 min-h-0">
          {/* Brand Header */}
          <div className="h-16 px-4 flex items-center justify-between border-b border-brand-border shrink-0">
            <div className="flex items-center gap-2.5">
              <img
                src="/brand/logo.png"
                alt="OrderPilot"
                className="h-8 w-auto object-contain"
              />
              <div>
                <span className="font-bold text-base tracking-tight text-brand-navy block leading-none">
                  OrderPilot
                </span>
                <span className="text-[11px] font-medium text-brand-muted mt-0.5 block">
                  {isSuperAdminRoute ? 'Super Admin Mode' : 'Operations Core'}
                </span>
              </div>
            </div>
            <button
              className="p-1 rounded-lg text-brand-muted hover:bg-brand-bg lg:hidden"
              onClick={() => setSidebarOpen(false)}
            >
              <X className="w-5 h-5" />
            </button>
          </div>

          {/* Active Mode Header Badge */}
          <div className="p-3 shrink-0">
            {isSuperAdminRoute ? (
              <div className="w-full flex items-center justify-between p-2.5 rounded-xl bg-purple-50 border border-purple-200">
                <div className="flex items-center gap-2.5 min-w-0">
                  <div className="w-8 h-8 rounded-lg bg-purple-600 flex items-center justify-center text-white shrink-0 shadow-sm">
                    <ShieldAlert className="w-4.5 h-4.5" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs font-bold text-brand-navy truncate leading-tight">
                      Control Tower
                    </p>
                    <p className="text-[11px] font-semibold text-purple-700 truncate leading-tight mt-0.5">
                      Platform Superadmin
                    </p>
                  </div>
                </div>
              </div>
            ) : (
              <div className="w-full flex items-center justify-between p-2.5 rounded-xl bg-brand-bg border border-brand-border">
                <div className="flex items-center gap-2.5 min-w-0">
                  <div className="w-8 h-8 rounded-lg bg-brand-primary-light flex items-center justify-center text-brand-primary shrink-0">
                    <Store className="w-4 h-4" />
                  </div>
                  <div className="min-w-0">
                    <p className="text-xs font-semibold text-brand-navy truncate leading-tight">
                      {currentWorkspace.name}
                    </p>
                    <p className="text-[11px] font-medium text-brand-primary truncate leading-tight mt-0.5">
                      {config.badge}
                    </p>
                  </div>
                </div>
              </div>
            )}
          </div>

          {/* Navigation Links */}
          <div className="flex-1 overflow-y-auto px-3 py-1 space-y-4">
            {isSuperAdminRoute ? (
              /* Dedicated Super Admin Mode Navigation (No Store Owner Tabs) */
              <div className="space-y-4">
                <div className="space-y-1">
                  <p className="px-3 text-[11px] font-semibold text-purple-700 uppercase tracking-wider">
                    Super Admin Controls
                  </p>
                  <div className="space-y-0.5">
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
                              'flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-semibold transition-colors',
                              isActive
                                ? 'bg-purple-600 text-white shadow-sm'
                                : 'text-brand-slate hover:bg-purple-50 hover:text-purple-700'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <div className="flex items-center gap-3">
                              <Icon
                                className={cn(
                                  'w-4 h-4',
                                  isActive ? 'text-white' : 'text-purple-600'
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

                <div className="pt-3 border-t border-brand-border/60 space-y-1">
                  <p className="px-3 text-[11px] font-semibold text-brand-muted uppercase tracking-wider">
                    Store View
                  </p>
                  <NavLink
                    to="/dashboard"
                    onClick={() => setSidebarOpen(false)}
                    className="flex items-center gap-3 px-3 py-2 rounded-xl text-xs font-semibold text-brand-slate hover:bg-brand-bg hover:text-brand-navy transition-colors"
                  >
                    <Store className="w-4 h-4 text-brand-primary" />
                    <span>Switch to Store Workspace</span>
                  </NavLink>
                </div>
              </div>
            ) : (
              /* Store Owner Navigation */
              <>
                {/* Group 1: Operations */}
                <div className="space-y-1">
                  <p className="px-3 text-[11px] font-semibold text-brand-muted uppercase tracking-wider">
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
                            className={({ isActive }) =>
                              cn(
                                'flex items-center justify-between px-3 py-2 rounded-xl text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-brand-primary text-white shadow-sm'
                                  : 'text-brand-slate hover:bg-brand-bg hover:text-brand-navy'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <>
                                <div className="flex items-center gap-3">
                                  <Icon
                                    className={cn(
                                      'w-4 h-4',
                                      isActive ? 'text-white' : 'text-brand-muted'
                                    )}
                                  />
                                  <span>{item.label}</span>
                                </div>
                                {item.badge && !isActive && (
                                  <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-status-warning-bg text-status-warning-text">
                                    {item.badge}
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
                  <p className="px-3 text-[11px] font-semibold text-brand-muted uppercase tracking-wider">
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
                            className={({ isActive }) =>
                              cn(
                                'flex items-center justify-between px-3 py-2 rounded-xl text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-brand-primary text-white shadow-sm'
                                  : 'text-brand-slate hover:bg-brand-bg hover:text-brand-navy'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <>
                                <div className="flex items-center gap-3">
                                  <Icon
                                    className={cn(
                                      'w-4 h-4',
                                      isActive ? 'text-white' : 'text-brand-muted'
                                    )}
                                  />
                                  <span>{item.label}</span>
                                </div>
                                {item.label === 'WhatsApp' && (
                                  <div className="flex items-center gap-1.5">
                                    <span className="w-2 h-2 rounded-full bg-status-success animate-pulse" />
                                    <span
                                      className={cn(
                                        'text-[10px] font-semibold px-1.5 py-0.2 rounded-full',
                                        isActive
                                          ? 'bg-white/20 text-white'
                                          : 'bg-brand-primary-light text-brand-primary-hover'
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
                  <p className="px-3 text-[11px] font-semibold text-brand-muted uppercase tracking-wider">
                    Growth & Intelligence
                  </p>
                  <div className="space-y-0.5">
                    {config.navItems
                      .filter((item) => item.section === 'growth' || item.section === 'ai')
                      .map((item) => {
                        const Icon = iconMap[item.icon] || Brain;
                        return (
                          <NavLink
                            key={item.href}
                            to={item.href}
                            className={({ isActive }) =>
                              cn(
                                'flex items-center justify-between px-3 py-2 rounded-xl text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-brand-primary text-white shadow-sm'
                                  : 'text-brand-slate hover:bg-brand-bg hover:text-brand-navy'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <div className="flex items-center gap-3">
                                <Icon
                                  className={cn(
                                    'w-4 h-4',
                                    isActive ? 'text-white' : 'text-brand-muted'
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

                {/* Group 4: System */}
                <div className="space-y-1">
                  <p className="px-3 text-[11px] font-semibold text-brand-muted uppercase tracking-wider">
                    System
                  </p>
                  <div className="space-y-0.5">
                    {config.navItems
                      .filter((item) => item.section === 'system')
                      .map((item) => {
                        const Icon = iconMap[item.icon] || Settings;
                        return (
                          <NavLink
                            key={item.href}
                            to={item.href}
                            className={({ isActive }) =>
                              cn(
                                'flex items-center justify-between px-3 py-2 rounded-xl text-sm font-medium transition-colors',
                                isActive
                                  ? 'bg-brand-primary text-white shadow-sm'
                                  : 'text-brand-slate hover:bg-brand-bg hover:text-brand-navy'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <div className="flex items-center gap-3">
                                <Icon
                                  className={cn(
                                    'w-4 h-4',
                                    isActive ? 'text-white' : 'text-brand-muted'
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
          <div className="px-3 pt-2 shrink-0 bg-white border-t border-brand-border/60">
            <NavLink
              to="/superadmin"
              onClick={() => setSidebarOpen(false)}
              className="flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-bold text-purple-700 bg-purple-50 hover:bg-purple-100 transition-colors border border-purple-200 shadow-xs"
            >
              <ShieldAlert className="w-4 h-4 text-purple-600" />
              <span>Switch to Super Admin</span>
            </NavLink>
          </div>
        )}

        {/* User Profile Card */}
        <div className="p-3 border-t border-brand-border shrink-0 bg-white">
          <div className="flex items-center justify-between p-1.5 rounded-xl hover:bg-brand-bg transition-colors">
            <div className="flex items-center gap-2.5 min-w-0">
              <div className="relative">
                <div className="w-8 h-8 rounded-full bg-brand-navy flex items-center justify-center text-white text-xs font-bold">
                  {currentUser.name
                    .split(' ')
                    .map((n) => n[0])
                    .join('')}
                </div>
                <span className="absolute bottom-0 right-0 w-2.5 h-2.5 rounded-full bg-status-success ring-2 ring-white" />
              </div>
              <div className="min-w-0">
                <p className="text-xs font-semibold text-brand-navy truncate leading-tight">
                  {currentUser.name}
                </p>
                <p className="text-[11px] text-brand-muted truncate leading-tight mt-0.5">
                  {currentUser?.is_superadmin ? 'Superadmin • Online' : 'Owner • Online'}
                </p>
              </div>
            </div>

            <button
              type="button"
              onClick={handleLogout}
              title="Log out"
              className="p-1.5 rounded-lg text-brand-muted hover:text-red-600 hover:bg-red-50 transition-colors shrink-0"
            >
              <LogOut className="w-4 h-4" />
            </button>
          </div>
        </div>
      </aside>
    </>
  );
}
