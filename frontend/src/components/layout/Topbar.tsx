import { useWhatsAppInPlan } from '../../hooks/useFeatureLock';
import { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Loader2, AlertCircle, RefreshCw, ArrowLeft, Settings, Store } from 'lucide-react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { getVerticalConfig } from '../../verticals/registry';
import { BusinessLogoImage } from '../shared/BusinessLogoImage';
import { HeaderDateFilter } from './HeaderDateFilter';
import { NotificationPopover } from './NotificationPopover';
import { NotificationsModal } from './NotificationsModal';
import { MonthlyValidityChip } from './MonthlySubscriptionShell';
import { useAccessStatus } from '../../hooks/useAccessStatus';
import { isMonthlyAccess } from '../../lib/monthlyShell';
import {
  isPrimaryMobileTabPath,
  normalizeAppPath,
  resolvePageTitle,
} from './navConfig';
import { cn } from '../../lib/utils';

export function Topbar() {
  const location = useLocation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [isRefreshing, setIsRefreshing] = useState(false);
  const cleanPath = normalizeAppPath(location.pathname);
  const { sidebarCollapsed } = useUIStore();
  const { currentUser, currentWorkspace } = useWorkspaceStore();
  const { connection, everConnected } = useWhatsAppConnection();
  const { access } = useAccessStatus();

  const config = getVerticalConfig(currentWorkspace.vertical);
  const firstName = currentUser?.name ? currentUser.name.split(' ')[0] : '';
  const pageTitle = resolvePageTitle(cleanPath, config, firstName, access);
  const isPrimaryMobileTab = isPrimaryMobileTabPath(cleanPath, config.navItems, currentUser?.role);

  const showDateFilter =
    cleanPath === '/orders' ||
    cleanPath.startsWith('/analytics') ||
    cleanPath === '/customers';
  const showWhatsAppBadge = cleanPath === '/inbox';
  const isSettingsRoute = cleanPath === '/settings' || cleanPath.startsWith('/settings/');
  const waDotClass = connection.status === 'connected' ? 'bg-success' : 'bg-danger';
  const todayLabel = new Date().toLocaleDateString('en-GB', {
    weekday: 'long',
    day: 'numeric',
    month: 'short',
  });

  // The WhatsApp state in the top bar: a link to Settings, 44px tall on phones (a thumb target), with its full state as its name.
  const statusLink =
    'inline-flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9';

  const handleRefreshContent = async () => {
    if (isRefreshing) return;
    setIsRefreshing(true);
    try {
      await Promise.allSettled([
        queryClient.invalidateQueries({ refetchType: 'active' }),
        new Promise((resolve) => setTimeout(resolve, 400)),
      ]);
    } finally {
      setIsRefreshing(false);
    }
  };

  const handleMobileBack = () => {
    navigate('/dashboard');
  };

  const waInPlan = useWhatsAppInPlan();
  const renderWhatsAppBadge = () => {
    const status = connection.status;

    if (status === 'connected') {
      return (
        <Link
          to="/settings?tab=whatsapp"
          className={`${statusLink} border-success/20 bg-success-soft text-success hover:bg-success-soft/70`}
          title="WhatsApp connected. Manage it in Settings."
          aria-label="WhatsApp connected. Manage it in Settings."
          data-testid="topbar-whatsapp-status"
        >
          <span className="h-2 w-2 shrink-0 rounded-full bg-success" aria-hidden="true" />
          <span className="hidden sm:inline">WhatsApp connected</span>
          <span className="sm:hidden">Live</span>
        </Link>
      );
    }

    if (status === 'connecting' || status === 'reconnecting' || status === 'qr_ready') {
      const label = status === 'qr_ready' ? 'Scan the QR code' : 'Connecting';
      return (
        <Link
          to="/settings?tab=whatsapp"
          className={`${statusLink} border-warning/30 bg-warning-soft text-warning`}
          title={`WhatsApp: ${label.toLowerCase()}. Open Settings.`}
          aria-label={`WhatsApp: ${label.toLowerCase()}. Open Settings.`}
          data-testid="topbar-whatsapp-status"
        >
          <Loader2 className="h-4 w-4 shrink-0 motion-safe:animate-spin" aria-hidden="true" />
          <span className="hidden sm:inline">{label}</span>
          <span className="sm:hidden">Pairing</span>
        </Link>
      );
    }

    if (everConnected === false) {
      return (
        <Link
          to="/settings?tab=whatsapp"
          className={`${statusLink} border-warning/30 bg-warning-soft text-warning`}
          title="WhatsApp is not connected yet. Connect it in Settings."
          aria-label="WhatsApp is not connected yet. Connect it in Settings."
          data-testid="topbar-whatsapp-status"
        >
          <AlertCircle className="h-4 w-4 shrink-0" aria-hidden="true" />
          <span className="hidden sm:inline">Connect WhatsApp</span>
          <span className="sm:hidden">Connect</span>
        </Link>
      );
    }

    return (
      <Link
        to="/settings?tab=whatsapp"
        className={`${statusLink} border-danger/30 bg-danger-soft text-danger`}
        title="WhatsApp disconnected. Connect it in Settings."
        aria-label="WhatsApp disconnected. Connect it in Settings."
        data-testid="topbar-whatsapp-status"
      >
        <AlertCircle className="h-4 w-4 shrink-0" aria-hidden="true" />
        <span className="hidden sm:inline">WhatsApp disconnected</span>
        <span className="sm:hidden">Offline</span>
      </Link>
    );
  };

  return (
    <>
      <header className="sticky top-0 z-30 h-14 bg-paper border-b border-line px-3 sm:px-6 flex items-center justify-between gap-2 sm:gap-4">
        {/* Left: Option A slim mobile Store/Back bar (< lg) + Desktop Title & Store Context (lg+) */}
        <div className="flex items-center gap-2 sm:gap-3 min-w-0">
          {isPrimaryMobileTab ? (
            <div className="flex items-center gap-2.5 min-w-0 lg:hidden">
              <BusinessLogoImage
                src={currentWorkspace.logoUrl}
                alt={currentWorkspace.name}
                className="h-8 w-8 shrink-0 rounded-lg border border-line object-cover"
                fallback={
                  <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-line bg-accent-soft text-accent">
                    <Store className="h-4 w-4 stroke-[2]" aria-hidden="true" />
                  </div>
                }
              />
              <div className="min-w-0">
                <p className="text-sm font-bold leading-tight text-ink truncate">
                  {currentWorkspace.name}
                </p>
                <p className="flex items-center gap-1.5 text-xs font-medium text-ink-muted leading-tight">
                  <span className={cn('h-1.5 w-1.5 rounded-full shrink-0', waDotClass)} aria-hidden="true" />
                  <span className="truncate">{config.badge}</span>
                </p>
              </div>
            </div>
          ) : (
            <button
              type="button"
              onClick={handleMobileBack}
              className="inline-flex min-h-11 items-center gap-1.5 rounded-lg pr-2 text-base font-bold text-ink lg:hidden min-w-0"
              aria-label={`Back from ${pageTitle}`}
            >
              <ArrowLeft className="h-5 w-5 shrink-0 stroke-[2]" aria-hidden="true" />
              <span className="truncate">{pageTitle}</span>
            </button>
          )}

          <div className="hidden lg:flex items-baseline gap-2.5 min-w-0">
            <h1 className="text-lg font-bold tracking-tight text-ink truncate">
              {pageTitle}
            </h1>
            <span className="text-sm text-ink-muted truncate shrink-0">
              {sidebarCollapsed && currentWorkspace?.name ? `${currentWorkspace.name} · ${todayLabel}` : todayLabel}
            </span>
          </div>
        </div>

        {/* Right: Scoped Date Filter (desktop only; shown beside mobile in-page heading), WhatsApp Badge, Desktop Refresh, Mobile Settings Gear, Notifications */}
        <div className="flex items-center gap-1.5 sm:gap-2.5 shrink-0">
          {showDateFilter && (
            <div className="hidden lg:block">
              <HeaderDateFilter />
            </div>
          )}
          {/* A page can put its own buttons here (the Website page's Reset and Save). */}
          <div className="hidden items-center gap-2 empty:hidden lg:flex" id="topbar-actions" />
          {showWhatsAppBadge && waInPlan && renderWhatsAppBadge()}
          {isMonthlyAccess(access) && <MonthlyValidityChip />}
          <button
            type="button"
            onClick={() => void handleRefreshContent()}
            disabled={isRefreshing}
            title="Refresh view"
            aria-label="Refresh page content"
            className="hidden lg:inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-line bg-paper text-ink-muted transition-colors hover:bg-counter hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent disabled:opacity-60"
          >
            <RefreshCw className={`h-4 w-4 stroke-[1.75] ${isRefreshing ? 'animate-spin' : ''}`} aria-hidden="true" />
          </button>
          <Link
            to="/settings"
            title="Settings"
            aria-label="Settings"
            className={cn(
              'inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent lg:hidden',
              isSettingsRoute ? 'bg-accent-soft text-accent-strong' : 'text-ink-muted hover:bg-counter hover:text-ink',
            )}
          >
            <Settings className="h-5 w-5 stroke-[1.75]" aria-hidden="true" />
          </Link>
          <NotificationPopover />
        </div>
      </header>

      {/* View All Notifications Modal Popup */}
      <NotificationsModal />
    </>
  );
}

