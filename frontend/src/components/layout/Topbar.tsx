import { Menu, Loader2, AlertCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';
import { SearchInput } from '../shared/SearchInput';
import { HeaderDateFilter } from './HeaderDateFilter';
import { NotificationPopover } from './NotificationPopover';
import { NotificationsModal } from './NotificationsModal';

export function Topbar() {
  const { toggleSidebar } = useUIStore();
  const { currentUser } = useWorkspaceStore();
  const { connection } = useWhatsAppConnection();

  const renderWhatsAppBadge = () => {
    const status = connection.status;

    if (status === 'connected') {
      return (
        <Link
          to="/settings"
          className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-status-success-bg border border-status-success/20 text-status-success-text text-xs font-semibold hover:bg-emerald-100/60 transition-colors"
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
          className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-amber-50 border border-amber-200 text-amber-800 text-xs font-semibold hover:bg-amber-100 transition-colors"
          title="WhatsApp Connecting - Click to scan QR code"
        >
          <Loader2 className="w-3.5 h-3.5 animate-spin text-amber-600" />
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
        className="flex items-center gap-2 px-3 py-1.5 rounded-full bg-red-50 border border-red-200 text-red-700 text-xs font-semibold hover:bg-red-100 transition-colors"
        title="WhatsApp Disconnected - Click to connect"
      >
        <AlertCircle className="w-3.5 h-3.5 text-red-500" />
        <span className="hidden sm:inline">WhatsApp Disconnected</span>
        <span className="sm:hidden">Offline</span>
      </Link>
    );
  };

  return (
    <>
      <header className="sticky top-0 z-30 h-16 bg-white/95 backdrop-blur-sm border-b border-brand-border px-4 sm:px-6 flex items-center justify-between gap-4">
        {/* Left: Mobile Toggle & Search */}
        <div className="flex items-center gap-3 flex-1 max-w-lg">
          <button
            onClick={toggleSidebar}
            className="p-2 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg transition-colors lg:hidden shrink-0"
            aria-label="Toggle menu"
          >
            <Menu className="w-5 h-5" />
          </button>

          <div className="w-full">
            <SearchInput
              placeholder="Search orders, customers, menu items... (⌘K)"
              shortcut="⌘K"
            />
          </div>
        </div>

        {/* Right: Date Filter, Synced WhatsApp Badge, Notifications, Avatar */}
        <div className="flex items-center gap-2.5 sm:gap-4 shrink-0">
          {/* Header Date Range Filter Dropdown */}
          <HeaderDateFilter />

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

