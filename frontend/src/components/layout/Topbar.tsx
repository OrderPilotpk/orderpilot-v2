import { Menu, Loader2, AlertCircle } from 'lucide-react';
import { Link, useLocation } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { HeaderDateFilter } from './HeaderDateFilter';
import { NotificationPopover } from './NotificationPopover';
import { NotificationsModal } from './NotificationsModal';

export function Topbar() {
  const location = useLocation();
  const isDashboard = location.pathname === '/' || location.pathname === '/dashboard';
  const { toggleSidebar } = useUIStore();
  const { currentUser } = useWorkspaceStore();
  const { connection } = useWhatsAppConnection();

  // The WhatsApp state in the top bar: a link to Settings, 44px tall on phones (a thumb target), with its full state as its name.
  const statusLink =
    'inline-flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9';

  const renderWhatsAppBadge = () => {
    const status = connection.status;

    if (status === 'connected') {
      return (
        <Link
          to="/settings"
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
          to="/settings"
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

    return (
      <Link
        to="/settings"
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
      <header className="sticky top-0 z-30 h-16 bg-paper border-b border-line px-3 sm:px-6 flex items-center justify-between gap-2 sm:gap-4">
        {/* Left: Mobile Toggle */}
        <div className="flex items-center gap-2 sm:gap-3">
          <button
            onClick={toggleSidebar}
            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-ink-muted transition-colors hover:bg-counter hover:text-ink lg:hidden"
            aria-label="Toggle menu"
          >
            <Menu className="w-5 h-5" />
          </button>
        </div>

        {/* Right: Date Filter, Synced WhatsApp Badge, Notifications, Avatar */}
        <div className="flex items-center gap-1.5 sm:gap-4 shrink-0">
          {/* Header Date Range Filter Dropdown */}
          {!isDashboard && <HeaderDateFilter />}

          {/* Dynamic WhatsApp Connection Badge */}
          {renderWhatsAppBadge()}

          {/* Order Notifications Popover */}
          <NotificationPopover />

          {/* User Mini Avatar - Commented out as requested */}
          {/* <div className="w-8 h-8 rounded-full bg-brand-navy flex items-center justify-center text-white text-xs font-bold shrink-0">
            {currentUser.name
              .split(' ')
              .map((n) => n[0])
              .join('')}
          </div> */}
        </div>
      </header>

      {/* View All Notifications Modal Popup */}
      <NotificationsModal />
    </>
  );
}

