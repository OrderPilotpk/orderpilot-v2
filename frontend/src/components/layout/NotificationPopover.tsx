import { useState, useRef, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { Bell, ShoppingBag, CheckCheck, MessageSquare, ShieldCheck, ArrowRight, Receipt } from 'lucide-react';
import { useNotificationStore, AppNotification } from '../../store/notification.store';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { timeAgo, formatPKR, cn } from '../../lib/utils';

export function NotificationPopover() {
  const navigate = useNavigate();
  const {
    notifications,
    markAsRead,
    markAllAsRead,
    setModalOpen,
    getUnreadCount,
    syncNotificationsFromOrders,
  } = useNotificationStore();
  const { openOrderDetail } = useUIStore();
  const { orders } = useOrders({ limit: 20 });
  const { resetFilter } = useDateFilterStore();

  const [isOpen, setIsOpen] = useState(false);
  const popoverRef = useRef<HTMLDivElement>(null);

  // Sync notifications with real active orders
  useEffect(() => {
    if (orders) {
      syncNotificationsFromOrders(orders);
    }
  }, [orders, syncNotificationsFromOrders]);

  const unreadCount = getUnreadCount();
  const latestFive = notifications.slice(0, 5);

  // Close dropdown on click outside
  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (popoverRef.current && !popoverRef.current.contains(event.target as Node)) {
        setIsOpen(false);
      }
    };
    if (isOpen) {
      document.addEventListener('mousedown', handleClickOutside);
    }
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
    };
  }, [isOpen]);

  const handleNotificationClick = (item: AppNotification) => {
    markAsRead(item.id);

    if (item.orderId || item.orderNumber) {
      // 1. Navigate to Orders screen
      navigate('/orders');

      // 2. Reset date filter to ensure target order is visible
      resetFilter();

      // 3. Find matching order or fallback to notification orderId
      const targetOrder = orders.find((o) => {
        if (item.orderId && o.id === item.orderId) return true;
        if (!item.orderNumber) return false;
        const cleanNotifNum = item.orderNumber.replace('#', '').toLowerCase();
        const cleanOrdNum = o.orderNumber.replace('#', '').toLowerCase();
        return cleanOrdNum === cleanNotifNum || cleanOrdNum.endsWith(cleanNotifNum);
      });

      const orderIdToOpen = targetOrder ? targetOrder.id : item.orderId || orders[0]?.id;

      if (orderIdToOpen) {
        // Open order details drawer on orders screen
        openOrderDetail(orderIdToOpen);
      }
    }

    setIsOpen(false);
  };

  const handleViewAll = () => {
    setIsOpen(false);
    setModalOpen(true);
  };

  const renderIcon = (type: AppNotification['type']) => {
    switch (type) {
      case 'payment_verification':
        return <Receipt className="w-4 h-4 text-warning" />;
      case 'order_received':
        return <ShoppingBag className="w-4 h-4 text-brand-primary" />;
      case 'order_updated':
        return <CheckCheck className="w-4 h-4 text-accent-strong" />;
      case 'whatsapp_status':
        return <MessageSquare className="w-4 h-4 text-accent" />;
      default:
        return <ShieldCheck className="w-4 h-4 text-ink-muted" />;
    }
  };

  return (
    <div className="relative" ref={popoverRef}>
      {/* Bell Icon Button */}
      <button
        type="button"
        onClick={() => setIsOpen(!isOpen)}
        className="relative flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted transition-colors hover:bg-counter hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:h-9 sm:w-9"
        title="Notifications"
        aria-label={unreadCount > 0 ? `Notifications, ${unreadCount} unread` : 'Notifications'}
      >
        <Bell className="w-4 h-4" />
        {unreadCount > 0 && (
          <span aria-hidden="true" className="absolute top-1 right-1 flex h-4 w-4 items-center justify-center rounded-full bg-status-danger text-[10px] font-bold text-white ring-2 ring-white">
            {unreadCount > 9 ? '9+' : unreadCount}
          </span>
        )}
      </button>

      {/* Popover Dropdown (Latest 5 Notifications) */}
      {isOpen && (
        <div className="absolute right-0 mt-2 w-80 sm:w-96 bg-paper rounded-xl shadow-modal border border-brand-border z-50 overflow-hidden animate-in fade-in zoom-in-95 duration-100">
          {/* Header */}
          <div className="flex items-center justify-between px-4 py-3 bg-brand-bg/80 border-b border-brand-border">
            <div className="flex items-center gap-2">
              <span className="text-xs font-bold text-brand-navy">Notifications</span>
              {unreadCount > 0 && (
                <span className="px-2 py-0.5 rounded-full bg-brand-primary-light text-brand-primary text-[10px] font-bold">
                  {unreadCount} unread
                </span>
              )}
            </div>
            {unreadCount > 0 && (
              <button
                type="button"
                onClick={markAllAsRead}
                className="text-[11px] font-semibold text-brand-primary hover:underline"
              >
                Mark all read
              </button>
            )}
          </div>

          {/* List of Latest 5 */}
          <div className="max-h-[360px] overflow-y-auto divide-y divide-brand-border/60">
            {latestFive.length === 0 ? (
              <div className="p-6 text-center text-xs text-brand-muted">
                No notifications right now
              </div>
            ) : (
              latestFive.map((item) => (
                <div
                  key={item.id}
                  onClick={() => handleNotificationClick(item)}
                  className={cn(
                    'p-3.5 flex items-start gap-3 cursor-pointer hover:bg-counter transition-colors',
                    !item.read && 'bg-accent-soft/60'
                  )}
                >
                  <div className="p-2 rounded-lg bg-counter border border-brand-border/50 shrink-0 mt-0.5">
                    {renderIcon(item.type)}
                  </div>

                  <div className="flex-1 min-w-0">
                    <div className="flex items-center justify-between gap-1 mb-0.5">
                      <span className="font-bold text-xs text-brand-navy truncate">
                        {item.title}
                      </span>
                      <span className="text-[10px] text-brand-muted shrink-0 font-medium">
                        {timeAgo(item.timestamp)}
                      </span>
                    </div>

                    <p className="text-xs text-brand-slate line-clamp-2 leading-relaxed">
                      {item.message}
                    </p>

                    {item.total !== undefined && (
                      <span className="inline-block mt-1 text-[11px] font-bold text-brand-primary">
                        {formatPKR(item.total)}
                      </span>
                    )}
                  </div>

                  {!item.read && (
                    <span className="w-2 h-2 rounded-full bg-brand-primary shrink-0 mt-1.5" />
                  )}
                </div>
              ))
            )}
          </div>

          {/* Footer View All Button */}
          <div className="p-2.5 bg-brand-bg/80 border-t border-brand-border text-center">
            <button
              type="button"
              onClick={handleViewAll}
              className="w-full py-1.5 flex items-center justify-center gap-1.5 text-xs font-bold text-brand-navy hover:text-brand-primary transition-colors"
            >
              <span>View All Notifications</span>
              <ArrowRight className="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
