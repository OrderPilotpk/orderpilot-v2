import { NavLink } from 'react-router-dom';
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
} from 'lucide-react';
import { useNavigate } from 'react-router-dom';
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
  const { currentWorkspace, currentUser, clearAuth } = useWorkspaceStore();
  const { sidebarOpen, setSidebarOpen } = useUIStore();
  const config = getVerticalConfig(currentWorkspace.vertical);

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
                  Operations Core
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

          {/* Active Business Header Badge */}
          <div className="p-3 shrink-0">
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
          </div>

          {/* Navigation Links */}
          <div className="flex-1 overflow-y-auto px-3 py-1 space-y-4">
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
          </div>
        </div>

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
                  Owner • Online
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
