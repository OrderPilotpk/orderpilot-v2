import { useState } from 'react';
import { NavLink, Outlet, useNavigate } from 'react-router-dom';
import {
  ShieldAlert,
  Building2,
  Radio,
  Cpu,
  LayoutDashboard,
  ArrowLeft,
  LogOut,
  Menu,
  X,
  Activity,
} from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useUIStore } from '../../store/ui.store';
import { authApi } from '../../api/auth.api';
import { cn } from '../../lib/utils';

export function SuperAdminLayout() {
  const navigate = useNavigate();
  const { currentUser, clearAuth } = useWorkspaceStore();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  const handleLogout = async () => {
    await authApi.logout();
    clearAuth();
    navigate('/login', { replace: true });
  };

  const navItems = [
    { to: '/superadmin', label: 'Platform Overview', icon: LayoutDashboard, end: true },
    { to: '/superadmin/tenants', label: 'Tenant Management', icon: Building2 },
    { to: '/superadmin/gateway', label: 'WhatsApp Gateway', icon: Radio },
    { to: '/superadmin/ai', label: 'AI Usage & Quota', icon: Cpu },
  ];

  return (
    <div className="min-h-screen bg-brand-bg text-brand-navy flex flex-col font-sans antialiased">
      {/* Super Admin Top Header */}
      <header className="sticky top-0 z-30 bg-brand-navy text-white border-b border-brand-navy/80 shadow-md">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between">
          <div className="flex items-center gap-3">
            <button
              onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
              className="lg:hidden p-2 rounded-lg text-brand-slate hover:bg-white/10"
            >
              {mobileMenuOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
            </button>

            <div className="flex items-center gap-2.5">
              <div className="w-9 h-9 rounded-xl bg-gradient-to-tr from-purple-600 to-indigo-500 flex items-center justify-center shadow-lg shadow-purple-500/30">
                <ShieldAlert className="w-5 h-5 text-white" />
              </div>
              <div>
                <span className="font-bold text-lg tracking-tight text-white flex items-center gap-2">
                  OrderPilot <span className="text-xs px-2 py-0.5 rounded-full bg-purple-500/30 text-purple-300 font-semibold border border-purple-400/30">SUPERADMIN</span>
                </span>
                <p className="text-xs text-brand-slate font-medium hidden sm:block">
                  Control Tower & Multi-Tenant Platform Management
                </p>
              </div>
            </div>
          </div>

          <div className="flex items-center gap-3">
            <button
              onClick={() => navigate('/dashboard')}
              className="hidden sm:flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-white bg-white/10 hover:bg-white/20 rounded-lg transition-colors border border-white/10"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              Return to Workspace
            </button>

            <div className="h-4 w-px bg-white/20 hidden sm:block" />

            <div className="flex items-center gap-2">
              <div className="w-7 h-7 rounded-full bg-purple-600 flex items-center justify-center text-xs font-bold text-white shadow-inner">
                {currentUser?.name?.charAt(0) || 'A'}
              </div>
              <span className="text-xs font-semibold text-white/90 hidden md:block">{currentUser?.name}</span>
              <button
                onClick={handleLogout}
                title="Log out"
                className="p-1.5 rounded-lg text-brand-slate hover:text-red-400 hover:bg-white/10 transition-colors"
              >
                <LogOut className="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>
      </header>

      {/* Main Body */}
      <div className="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 flex flex-col lg:flex-row gap-6">
        {/* Navigation Sidebar */}
        <aside className="w-full lg:w-64 flex-shrink-0">
          <nav className={cn('space-y-1.5', mobileMenuOpen ? 'block' : 'hidden lg:block')}>
            <div className="text-xs font-bold uppercase tracking-wider text-brand-muted px-3 mb-2">
              Platform Administration
            </div>
            {navItems.map((item) => (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                onClick={() => setMobileMenuOpen(false)}
                className={({ isActive }) =>
                  cn(
                    'flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-semibold transition-all duration-200',
                    isActive
                      ? 'bg-purple-600 text-white shadow-md shadow-purple-600/20'
                      : 'text-brand-slate hover:text-brand-navy hover:bg-white/80'
                  )
                }
              >
                <item.icon className="w-4 h-4" />
                {item.label}
              </NavLink>
            ))}

            <div className="pt-4 border-t border-brand-border/60 mt-4">
              <button
                onClick={() => navigate('/dashboard')}
                className="w-full flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-semibold text-brand-slate hover:text-brand-navy hover:bg-white/80 transition-all"
              >
                <ArrowLeft className="w-4 h-4 text-purple-600" />
                Return to Store Workspace
              </button>
            </div>
          </nav>
        </aside>

        {/* Dynamic Route Content */}
        <main className="flex-1 min-w-0">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
