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

  const renderWhatsAppBadge = () => {
    const status = connection.status;

    if (status === 'connected') {
      return (
        <Link
          to="/settings"
          className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-status-success-bg border border-status-success/20 text-status-success-text text-xs font-semibold hover:bg-accent-soft/60 transition-colors"
          title="WhatsApp Connected - Click to manage settings"
        >
          <span className="relative flex h-2 w-2">
            <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-status-success opacity-75"></span>
            <span className="relative inline-flex rounded-full h-2 w-2 bg-status-success"></span>
          </span>
          <span className="hidden sm:inline">WhatsApp Connected</span>
          <span className="sm:hidden">Live</span>
        </Link>
      );
    }

    if (status === 'connecting' || status === 'reconnecting' || status === 'qr_ready') {
      return (
        <Link
          to="/settings"
          className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-warning-soft border border-warning/30 text-warning text-xs font-semibold transition-colors"
          title="WhatsApp Connecting - Click to scan QR code"
        >
          <Loader2 className="w-3.5 h-3.5 animate-spin text-warning" />
          <span className="hidden sm:inline">
            {status === 'qr_ready' ? 'Scan QR Code' : 'Connecting...'}
          </span>
          <span className="sm:hidden">Pairing</span>
        </Link>
      );
    }

    return (
      <Link
        to="/settings"
        className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-danger-soft border border-danger/30 text-danger text-xs font-semibold transition-colors"
        title="WhatsApp Disconnected - Click to connect"
      >
        <AlertCircle className="w-3.5 h-3.5 text-danger" />
        <span className="hidden sm:inline">WhatsApp Disconnected</span>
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

