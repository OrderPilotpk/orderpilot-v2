import { useWhatsAppInPlan } from '../../hooks/useFeatureLock';
import { useState } from 'react';
import { NavLink, useLocation, useNavigate } from 'react-router-dom';
import { LayoutGrid, Lock, LogOut, Store, X } from 'lucide-react';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { billingNavLabel } from '../../lib/monthlyShell';
import { useNotificationStore } from '../../store/notification.store';
import { getVerticalConfig } from '../../verticals/registry';
import { PREMIUM_FEATURE_BY_PATH, premiumLockFor } from '../../lib/premiumAccess';
import { roleLabel } from '../../lib/roleAccess';
import { authApi } from '../../api/auth.api';
import { ConfirmModal } from '../ui/confirm-modal';
import { cn } from '../../lib/utils';
import {
  getAccessibleNavItems,
  getMobilePrimaryTabs,
  navIconMap,
  normalizeAppPath,
} from './navConfig';

export function MobileBottomNav() {
  const location = useLocation();
  const navigate = useNavigate();
  const [moreOpen, setMoreOpen] = useState(false);
  const [confirmSignOutOpen, setConfirmSignOutOpen] = useState(false);

  const { currentWorkspace, currentUser, businesses, clearAuth, setWorkspace } = useWorkspaceStore();
  const openBusinessRole = businesses.find((b) => b.id === currentWorkspace.id)?.role;
  const effectiveRole = openBusinessRole ?? currentUser?.role;
  const unreadOrderCount = useNotificationStore(
    (s) =>
      s.notifications.filter(
        (n) => !n.read && (n.type === 'order_received' || n.type === 'payment_verification'),
      ).length,
  );

  const config = getVerticalConfig(currentWorkspace.vertical);
  const access = useWorkspaceStore(selectCurrentAccess);
  const navLabel = (item: { label: string; href: string }) => billingNavLabel(item.label, item.href, access);
  const accessibleItems = getAccessibleNavItems(config.navItems, currentUser?.role);
  const primaryTabs = getMobilePrimaryTabs(accessibleItems);
  const primaryHrefs = new Set(primaryTabs.map((item) => item.href));
  const moreItems = accessibleItems.filter((item) => !primaryHrefs.has(item.href));

  const cleanPath = normalizeAppPath(location.pathname);
  const isMoreActive = moreItems.some(
    (item) => cleanPath === item.href || cleanPath.startsWith(`${item.href}/`),
  );

  const waInPlan = useWhatsAppInPlan();
  const waConnected = Boolean(currentWorkspace.whatsappConnected);
  const waDotClass = waConnected ? 'bg-success' : 'bg-danger';

  const handleLogout = async () => {
    clearAuth();
    setConfirmSignOutOpen(false);
    setMoreOpen(false);
    navigate('/login', { replace: true });
    try {
      await authApi.logout();
    } catch {
      // Ignore background logout network errors
    }
  };

  return (
    <>
      <nav
        aria-label="Mobile navigation"
        data-testid="mobile-bottom-nav"
        className="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-paper pb-[env(safe-area-inset-bottom)] lg:hidden"
      >
        <div className="grid h-16 grid-cols-5 items-stretch px-1">
          {primaryTabs.map((item) => {
            const Icon = navIconMap[item.icon] || Store;
            const tabLabel = item.href === '/dashboard' ? 'Home' : navLabel(item);
            return (
              <NavLink
                key={item.href}
                to={item.href}
                end={item.href === '/dashboard'}
                onClick={() => setMoreOpen(false)}
                className={({ isActive }) =>
                  cn(
                    'relative flex flex-col items-center justify-center gap-0.5 rounded-lg px-1 text-xs transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent',
                    isActive ? 'font-semibold text-accent-strong' : 'font-medium text-ink-muted hover:text-ink',
                  )
                }
              >
                {({ isActive }) => (
                  <>
                    <span className="relative inline-flex items-center justify-center">
                      <Icon
                        className={cn(
                          'h-5 w-5 stroke-[1.85]',
                          isActive ? 'text-accent' : 'text-ink-subtle',
                        )}
                        aria-hidden="true"
                      />
                      {item.href === '/orders' && unreadOrderCount > 0 && (
                        <span
                          aria-label={`${unreadOrderCount} unread order notifications`}
                          className="absolute -right-2.5 -top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] font-bold leading-none tabular-nums text-white"
                        >
                          {unreadOrderCount > 99 ? '99+' : unreadOrderCount}
                        </span>
                      )}
                    </span>
                    <span className="flex max-w-full items-center gap-0.5">
                      <span className="truncate">{tabLabel}</span>
                      {PREMIUM_FEATURE_BY_PATH[item.href] && premiumLockFor(PREMIUM_FEATURE_BY_PATH[item.href], currentWorkspace.features, Boolean(currentUser?.is_superadmin), currentWorkspace.entitlements) !== null && (
                        <Lock aria-label="Locked" data-testid={`lock-${item.href.slice(1)}`} className="h-3 w-3 shrink-0 text-ink-subtle" />
                      )}
                    </span>
                  </>
                )}
              </NavLink>
            );
          })}

          <button
            type="button"
            onClick={() => setMoreOpen((v) => !v)}
            aria-expanded={moreOpen}
            aria-label="More sections"
            className={cn(
              'flex flex-col items-center justify-center gap-0.5 rounded-lg px-1 text-xs transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent',
              moreOpen || isMoreActive ? 'font-semibold text-accent-strong' : 'font-medium text-ink-muted hover:text-ink',
            )}
          >
            <LayoutGrid
              className={cn(
                'h-5 w-5 stroke-[1.85]',
                moreOpen || isMoreActive ? 'text-accent' : 'text-ink-subtle',
              )}
              aria-hidden="true"
            />
            <span>More</span>
          </button>
        </div>
      </nav>

      {/* Slide-up "More" Sections Sheet */}
      {moreOpen && (
        <div
          className="fixed inset-0 z-40 flex items-end bg-ink/40 lg:hidden"
          onClick={() => setMoreOpen(false)}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-label="All sections"
            data-testid="mobile-more-sheet"
            onClick={(e) => e.stopPropagation()}
            className="w-full max-h-[82vh] overflow-y-auto rounded-t-2xl border-t border-line bg-paper p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] space-y-4 shadow-raised"
          >
            <div className="mx-auto h-1 w-10 rounded-full bg-line-strong" aria-hidden="true" />

            <div className="flex items-center justify-between gap-3">
              <div className="min-w-0">
                <p className="text-base font-bold text-ink truncate">{currentWorkspace.name}</p>
                <p className="text-xs text-ink-muted">
                  {currentUser?.name || 'User'} · {roleLabel(effectiveRole, Boolean(currentUser?.is_superadmin))}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setMoreOpen(false)}
                aria-label="Close sections"
                className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-line bg-paper text-ink-muted hover:bg-counter hover:text-ink"
              >
                <X className="h-5 w-5" aria-hidden="true" />
              </button>
            </div>

            {businesses.length > 1 && (
              <div className="space-y-1.5">
                <label htmlFor="mobile-store-switcher" className="text-xs font-medium text-ink-muted">
                  Switch business
                </label>
                <select
                  id="mobile-store-switcher"
                  value={currentWorkspace.id}
                  onChange={(e) => {
                    const nextBiz = businesses.find((b) => b.id === e.target.value);
                    if (nextBiz) {
                      setWorkspace(nextBiz);
                      setMoreOpen(false);
                    }
                  }}
                  className="h-11 w-full rounded-lg border border-line-strong bg-paper px-3 text-sm font-medium text-ink"
                >
                  {businesses.map((biz) => (
                    <option key={biz.id} value={biz.id}>
                      {biz.name}
                    </option>
                  ))}
                </select>
              </div>
            )}

            <div className="grid grid-cols-3 gap-2">
              {moreItems.map((item) => {
                const Icon = navIconMap[item.icon] || Store;
                const premiumFeature = PREMIUM_FEATURE_BY_PATH[item.href];
                const locked = premiumFeature
                  ? premiumLockFor(
                      premiumFeature,
                      currentWorkspace.features,
                      Boolean(currentUser?.is_superadmin),
                      currentWorkspace.entitlements,
                    ) !== null
                  : false;

                return (
                  <NavLink
                    key={item.href}
                    to={item.href}
                    onClick={() => setMoreOpen(false)}
                    className={({ isActive }) =>
                      cn(
                        'relative flex min-h-20 flex-col items-center justify-center gap-1.5 rounded-xl border p-2.5 text-center transition-colors',
                        isActive
                          ? 'border-accent bg-accent-soft text-accent-strong font-semibold'
                          : 'border-line bg-counter text-ink hover:border-line-strong',
                      )
                    }
                  >
                    <span className="relative inline-flex">
                      <Icon className="h-5 w-5 stroke-[1.8]" aria-hidden="true" />
                      {item.href === '/inbox' && waInPlan && (
                        <span
                          className={cn('absolute -right-1.5 -top-1 h-2 w-2 rounded-full ring-2 ring-counter', waDotClass)}
                          aria-hidden="true"
                        />
                      )}
                      {locked && (
                        <Lock
                          aria-label="Locked"
                          data-testid={`lock-${item.href.slice(1)}`}
                          className="absolute -right-2 -top-1.5 h-3.5 w-3.5 text-ink-subtle"
                        />
                      )}
                    </span>
                    <span className="text-xs leading-tight">{navLabel(item)}</span>
                  </NavLink>
                );
              })}
            </div>

            <div className="border-t border-line pt-3">
              <button
                type="button"
                onClick={() => {
                  setMoreOpen(false);
                  setConfirmSignOutOpen(true);
                }}
                className="flex h-11 w-full items-center justify-center gap-2 rounded-lg border border-line bg-paper text-sm font-semibold text-danger hover:bg-danger-soft"
              >
                <LogOut className="h-4 w-4 stroke-[1.8]" aria-hidden="true" />
                <span>Sign out</span>
              </button>
            </div>
          </div>
        </div>
      )}

      <ConfirmModal
        isOpen={confirmSignOutOpen}
        onClose={() => setConfirmSignOutOpen(false)}
        title="Sign out of OrderPilot?"
        description="You will need to sign in again to manage orders, WhatsApp chats, and store settings."
        confirmText="Sign out"
        cancelText="Stay signed in"
        variant="danger"
        onConfirm={handleLogout}
      />
    </>
  );
}
