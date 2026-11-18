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
          className="fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-xs lg:hidden"
          onClick={() => setSidebarOpen(false)}
        />
      )}

      <aside
        className={cn(
          'fixed top-0 bottom-0 left-0 z-50 w-64 bg-white border-r border-slate-200/80 flex flex-col justify-between transition-transform duration-200 ease-in-out select-none',
          sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'
        )}
      >
        <div className="flex flex-col flex-1 min-h-0">
          {/* Brand & Workspace Top Header */}
          {isSuperAdminRoute ? (
            <>
              <div className="h-16 px-4 flex items-center justify-between border-b border-slate-100 shrink-0">
                <div className="flex items-center gap-2.5">
                  <img
                    src="/brand/logo.png"
                    alt="OrderPilot"
                    className="h-8 w-auto object-contain"
                  />
                  <div>
                    <span className="font-bold text-base tracking-tight text-slate-900 block leading-none">
                      OrderPilot
                    </span>
                    <span className="text-[11px] font-medium text-slate-400 mt-0.5 block">
                      Super Admin Mode
                    </span>
                  </div>
                </div>
                <button
                  className="p-1.5 rounded-lg text-slate-400 hover:bg-slate-100 lg:hidden"
                  onClick={() => setSidebarOpen(false)}
                >
                  <X className="w-5 h-5" />
                </button>
              </div>

              {/* Super Admin Mode Header Badge */}
              <div className="p-3 shrink-0">
                <div className="w-full flex items-center justify-between p-2.5 rounded-xl bg-purple-50 border border-purple-200">
                  <div className="flex items-center gap-2.5 min-w-0">
                    <div className="w-8 h-8 rounded-lg bg-purple-600 flex items-center justify-center text-white shrink-0 shadow-xs">
                      <ShieldAlert className="w-4.5 h-4.5" />
                    </div>
                    <div className="min-w-0">
                      <p className="text-xs font-bold text-slate-900 truncate leading-tight">
                        Control Tower
                      </p>
                      <p className="text-[11px] font-semibold text-purple-700 truncate leading-tight mt-0.5">
                        Platform Superadmin
                      </p>
                    </div>
                  </div>
                </div>
              </div>
            </>
          ) : (
            <div className="h-20 px-4 flex items-center justify-between border-b border-slate-100 shrink-0">
              <div className="flex items-center gap-3 min-w-0 flex-1">
                <BusinessLogoImage
                  src={currentWorkspace.logoUrl}
                  alt={currentWorkspace.name}
                  className="w-10 h-10 rounded-xl object-cover shrink-0 border border-emerald-100 shadow-xs"
                  fallback={
                    <div className="w-10 h-10 rounded-xl bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0 shadow-xs">
                      <Store className="w-5 h-5 stroke-[2]" />
                    </div>
                  }
                />
                <div className="min-w-0 flex-1">
                  <p className="font-bold text-sm text-slate-900 truncate leading-snug tracking-tight">
                    {currentWorkspace.name}
                  </p>
                  <div className="flex items-center gap-1.5 mt-0.5">
                    <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A] shrink-0" />
                    <span className="text-[11px] font-semibold text-[#16A34A] truncate leading-none">
                      {config.badge}
                    </span>
                  </div>
                </div>
              </div>
              <button
                className="p-1.5 rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 lg:hidden shrink-0 ml-1 transition-colors"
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
                  <p className="px-3 text-[11px] font-bold text-purple-700 uppercase tracking-wider mb-2">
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
                              'group flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-medium transition-all',
                              isActive
                                ? 'bg-purple-600 text-white font-semibold shadow-xs'
                                : 'text-slate-600 hover:bg-purple-50 hover:text-purple-700'
                            )
                          }
                        >
                          {({ isActive }) => (
                            <div className="flex items-center gap-3">
                              <Icon
                                className={cn(
                                  'w-4.5 h-4.5 shrink-0 transition-colors',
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

                <div className="pt-3 border-t border-slate-100 space-y-1">
                  <p className="px-3 text-[11px] font-bold text-slate-400 uppercase tracking-wider mb-2">
                    Store View
                  </p>
                  <NavLink
                    to="/dashboard"
                    onClick={() => setSidebarOpen(false)}
                    className="flex items-center gap-3 px-3 py-2.5 rounded-xl text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors"
                  >
                    <Store className="w-4.5 h-4.5 text-[#16A34A]" />
                    <span>Switch to Store Workspace</span>
                  </NavLink>
                </div>
              </div>
            ) : (

              /* Store Owner Navigation */
              <>
                {/* Group 1: Operations */}
                <div className="space-y-1">
                  <p className="px-3 text-[11px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">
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
                                'group flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-medium transition-all',
                                isActive
                                  ? 'bg-[#16A34A] text-white font-semibold shadow-xs'
                                  : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <>
                                <div className="flex items-center gap-3">
                                  <Icon
                                    className={cn(
                                      'w-4.5 h-4.5 shrink-0 transition-colors',
                                      isActive ? 'text-white stroke-[2]' : 'text-slate-400 group-hover:text-slate-600 stroke-[1.75]'
                                    )}
                                  />
                                  <span>{item.label}</span>
                                </div>
                                {item.badge === 'Live' && !isActive && (
                                  <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-600 border border-amber-200/60 leading-tight">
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
                  <p className="px-3 text-[11px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">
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
                                'group flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-medium transition-all',
                                isActive
                                  ? 'bg-[#16A34A] text-white font-semibold shadow-xs'
                                  : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <>
                                <div className="flex items-center gap-3">
                                  <Icon
                                    className={cn(
                                      'w-4.5 h-4.5 shrink-0 transition-colors',
                                      isActive ? 'text-white stroke-[2]' : 'text-slate-400 group-hover:text-slate-600 stroke-[1.75]'
                                    )}
                                  />
                                  <span>{item.label}</span>
                                </div>
                                {item.label === 'WhatsApp' && (
                                  <div className="flex items-center gap-1.5">
                                    <span
                                      className={cn(
                                        'w-1.5 h-1.5 rounded-full',
                                        isActive ? 'bg-white' : 'bg-emerald-500'
                                      )}
                                    />
                                    <span
                                      className={cn(
                                        'text-[10px] font-semibold px-2 py-0.5 rounded-full',
                                        isActive
                                          ? 'bg-white/20 text-white'
                                          : 'bg-emerald-50 text-emerald-700 border border-emerald-200/60'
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
                  <p className="px-3 text-[11px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">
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
                                'group flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-medium transition-all',
                                isActive
                                  ? 'bg-[#16A34A] text-white font-semibold shadow-xs'
                                  : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <div className="flex items-center gap-3">
                                <Icon
                                  className={cn(
                                    'w-4.5 h-4.5 shrink-0 transition-colors',
                                    isActive ? 'text-white stroke-[2]' : 'text-slate-400 group-hover:text-slate-600 stroke-[1.75]'
                                  )}
                                />
                                <span>{item.label}</span>
                                {locked && <Lock aria-label="Locked" data-testid={`lock-${item.href.slice(1)}`} className={cn('w-3.5 h-3.5 shrink-0', isActive ? 'text-white/80' : 'text-slate-400')} />}
                              </div>
                            )}
                          </NavLink>
                        );
                      })}
                  </div>
                </div>

                {/* Group 4: System */}
                <div className="space-y-1">
                  <p className="px-3 text-[11px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">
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
                                'group flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-medium transition-all',
                                isActive
                                  ? 'bg-[#16A34A] text-white font-semibold shadow-xs'
                                  : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                              )
                            }
                          >
                            {({ isActive }) => (
                              <div className="flex items-center gap-3">
                                <Icon
                                  className={cn(
                                    'w-4.5 h-4.5 shrink-0 transition-colors',
                                    isActive ? 'text-white stroke-[2]' : 'text-slate-400 group-hover:text-slate-600 stroke-[1.75]'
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
          <div className="px-3.5 pt-2 shrink-0 bg-white border-t border-slate-100">
            <NavLink
              to="/admin"
              onClick={() => setSidebarOpen(false)}
              className="flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-bold text-purple-700 bg-purple-50 hover:bg-purple-100 transition-colors border border-purple-200 shadow-xs"
            >
              <ShieldAlert className="w-4 h-4 text-purple-600" />
              <span>Switch to Super Admin</span>
            </NavLink>
          </div>
        )}

        {/* User Profile Card */}
        <div className="p-3.5 border-t border-slate-100 shrink-0 bg-white">
          <div className="flex items-center justify-between p-1 rounded-xl">
            <div className="flex items-center gap-3 min-w-0">
              <div className="relative shrink-0">
                <div className="w-9 h-9 rounded-full bg-slate-900 flex items-center justify-center text-white text-xs font-bold shadow-xs">
                  {currentUser.name
                    .split(' ')
                    .map((n) => n[0])
                    .slice(0, 2)
                    .join('')}
                </div>
                <span className="absolute bottom-0 right-0 w-2.5 h-2.5 rounded-full bg-[#16A34A] ring-2 ring-white" />
              </div>
              <div className="min-w-0">
                <p className="text-xs font-bold text-slate-900 truncate leading-snug">
                  {currentUser.name}
                </p>
                <p className="text-[11px] font-medium text-slate-400 truncate leading-snug mt-0.5">
                  {currentUser?.is_superadmin ? 'Superadmin • Online' : 'Owner • Online'}
                </p>
              </div>
            </div>

            <button
              type="button"
              onClick={handleLogout}
              title="Log out"
              className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors shrink-0"
            >
              <LogOut className="w-4.5 h-4.5 stroke-[1.75]" />
            </button>
          </div>
        </div>
      </aside>
    </>
  );
}
