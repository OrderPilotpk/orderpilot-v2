import { useState, useRef, useEffect, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { isMonthlyAccess } from '../../lib/monthlyShell';
import { paygNotificationsApi, paygNotificationsKey } from '../../features/settings/api/paygNotificationsApi';
import { Bell, ShoppingBag, CheckCheck, MessageSquare, ShieldCheck, ArrowRight, Receipt } from 'lucide-react';
import { useNotificationStore, AppNotification } from '../../store/notification.store';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import type { Order } from '../../types';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { timeAgo, formatPKR, cn } from '../../lib/utils';

/**
 * The orders list as a smaller `limit` poll would return it, cut from the shared list: every open order plus the newest `limit`
 * finished ones (the server sends the list newest first). Lets the bell read the one shared poll instead of polling a second list.
 */
export function withinOrdersLimit(orders: Order[], limit: number): Order[] {
  let finished = 0;

  return orders.filter((o) => (o.status !== 'completed' && o.status !== 'cancelled') || finished++ < limit);
}

export function NotificationPopover() {
  const navigate = useNavigate();
  const {
    notifications,
    markAsRead,
    markAllAsRead,
    setModalOpen,
    getUnreadCount,
    syncNotificationsFromOrders,
    syncBillingNotices,
  } = useNotificationStore();
  const workspaceId = useWorkspaceStore((st) => st.currentWorkspace.id);
  const role = String(useWorkspaceStore((st) => st.currentUser.role) || '').toLowerCase();
  // A monthly restaurant has no wallet notices: the PAYG feed is never requested for it, and any left in the bell are cleared.
  const monthly = isMonthlyAccess(useWorkspaceStore(selectCurrentAccess));
  const canSeeBilling = (role === 'owner' || role === 'manager') && !monthly;
  // Billing notices (wallet, trial, access) join orders in the bell; the server decides what exists, this only lists it.
  const billing = useQuery({ queryKey: paygNotificationsKey(workspaceId), queryFn: paygNotificationsApi.list, enabled: Boolean(workspaceId) && canSeeBilling, staleTime: 60_000, refetchInterval: 300_000 });
  useEffect(() => {
    if (monthly) syncBillingNotices([]);
    else if (billing.data) syncBillingNotices(billing.data);
  }, [billing.data, monthly, syncBillingNotices]);
  const { openOrderDetail } = useUIStore();
  // Reads the shared orders list polled by the alert center (no second poll), cut to what the bell always showed.
  const { orders: sharedOrders } = useOrders({ pollingInterval: false });
  const orders = useMemo(() => (sharedOrders ? withinOrdersLimit(sharedOrders, 20) : sharedOrders), [sharedOrders]);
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

    if (item.link) {
      navigate(item.link);
      setIsOpen(false);
      return;
    }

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
      case 'billing':
        return <Receipt className="w-4 h-4 text-accent" />;
      case 'payment_verification':
        return <Receipt className="w-4 h-4 text-warning" />;
      case 'order_received':
        return <ShoppingBag className="w-4 h-4 text-accent" />;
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
        <Bell className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
        {unreadCount > 0 && (
          <span aria-hidden="true" className="absolute top-1 right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] font-bold leading-none tabular-nums text-white ring-2 ring-paper sm:top-0.5 sm:right-0.5">
            {unreadCount > 9 ? '9+' : unreadCount}
          </span>
        )}
      </button>

      {/* Popover Dropdown (Latest 5 Notifications) */}
      {isOpen && (
        <div className="absolute right-0 mt-2 w-80 max-w-[calc(100vw-1.5rem)] sm:w-96 bg-paper rounded-xl shadow-modal border border-line z-50 overflow-hidden animate-in fade-in zoom-in-95 duration-100">
          {/* Header */}
          <div className="flex items-center justify-between px-4 py-3 bg-counter/80 border-b border-line">
            <div className="flex items-center gap-2">
              <span className="text-xs font-bold text-ink">Notifications</span>
              {unreadCount > 0 && (
                <span className="px-2 py-0.5 rounded-full bg-accent-soft text-accent text-[10px] font-bold">
                  {unreadCount} unread
                </span>
              )}
            </div>
            {unreadCount > 0 && (
              <button
                type="button"
                onClick={markAllAsRead}
                className="text-[11px] font-semibold text-accent hover:underline"
              >
                Mark all read
              </button>
            )}
          </div>

          {/* List of Latest 5 */}
          <div className="max-h-[360px] overflow-y-auto divide-y divide-line/60">
            {latestFive.length === 0 ? (
              <div className="p-6 text-center text-xs text-ink-muted">
                No notifications right now
              </div>
            ) : (
              latestFive.map((item) => (
                <button
                  type="button"
                  key={item.id}
                  onClick={() => handleNotificationClick(item)}
                  className={cn(
                    'w-full text-left p-3.5 flex items-start gap-3 cursor-pointer hover:bg-counter transition-colors',
                    !item.read && 'bg-accent-soft/60'
                  )}
                >
                  <span className="p-2 rounded-lg bg-counter border border-line/50 shrink-0 mt-0.5">
                    {renderIcon(item.type)}
                  </span>

                  <span className="flex-1 min-w-0 block">
                    <span className="flex items-center justify-between gap-1 mb-0.5">
                      <span className="font-bold text-xs text-ink truncate">
                        {item.title}
                      </span>
                      <span className="text-[10px] text-ink-muted shrink-0 font-medium">
                        {timeAgo(item.timestamp)}
                      </span>
                    </span>

                    <span className="block text-xs text-ink line-clamp-2 leading-relaxed">
                      {item.message}
                    </span>

                    {item.total !== undefined && (
                      <span className="inline-block mt-1 text-[11px] font-bold text-accent tabular-nums">
                        {formatPKR(item.total)}
                      </span>
                    )}
                  </span>

                  {!item.read && (
                    <span className="w-2 h-2 rounded-full bg-accent shrink-0 mt-1.5" />
                  )}
                </button>
              ))
            )}
          </div>

          {/* Footer View All Button */}
          <div className="p-2.5 bg-counter/80 border-t border-line text-center">
            <button
              type="button"
              onClick={handleViewAll}
              className="w-full py-1.5 flex items-center justify-center gap-1.5 text-xs font-bold text-ink hover:text-accent transition-colors"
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
