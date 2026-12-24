import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { X, Bell, CheckCheck, Trash2, ShoppingBag, MessageSquare, ShieldCheck, Clock, Receipt } from 'lucide-react';
import { useNotificationStore, AppNotification } from '../../store/notification.store';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { timeAgo, formatPKR, cn } from '../../lib/utils';
import { Button } from '../ui/button';

export function NotificationsModal() {
  const navigate = useNavigate();
  const {
    notifications,
    isModalOpen,
    setModalOpen,
    markAsRead,
    markAllAsRead,
    clearAll,
  } = useNotificationStore();
  const { openOrderDetail } = useUIStore();
  // Reads the shared orders list polled by the alert center (no second poll); only used to find the clicked order.
  const { orders } = useOrders({ pollingInterval: false });
  const { resetFilter } = useDateFilterStore();

  const [activeTab, setActiveTab] = useState<'all' | 'unread'>('all');

  if (!isModalOpen) return null;

  const filtered = notifications.filter((n) => {
    if (activeTab === 'unread') return !n.read;
    return true;
  });

  const unreadCount = notifications.filter((n) => !n.read).length;

  const handleItemClick = (item: AppNotification) => {
    markAsRead(item.id);

    if (item.link) {
      navigate(item.link);
      setModalOpen(false);
      return;
    }

    if (item.orderId || item.orderNumber) {
      // 1. Navigate to Orders screen
      navigate('/orders');

      // 2. Reset date filter to ensure target order is visible
      resetFilter();

      // 3. Find matching order or fallback
      const targetOrder = orders.find((o) => {
        if (item.orderId && o.id === item.orderId) return true;
        if (!item.orderNumber) return false;
        const cleanNotifNum = item.orderNumber.replace('#', '').toLowerCase();
        const cleanOrdNum = o.orderNumber.replace('#', '').toLowerCase();
        return cleanOrdNum === cleanNotifNum || cleanOrdNum.endsWith(cleanNotifNum);
      });

      const orderIdToOpen = targetOrder ? targetOrder.id : item.orderId || orders[0]?.id;

      if (orderIdToOpen) {
        openOrderDetail(orderIdToOpen);
      }
    }

    setModalOpen(false);
  };

  const renderIcon = (type: AppNotification['type']) => {
    switch (type) {
      case 'billing':
        return <Receipt className="w-4 h-4 text-accent" />;
      case 'payment_verification':
        return <Receipt className="w-5 h-5 text-warning" />;
      case 'order_received':
        return <ShoppingBag className="w-5 h-5 text-accent" />;
      case 'order_updated':
        return <CheckCheck className="w-5 h-5 text-accent-strong" />;
      case 'whatsapp_status':
        return <MessageSquare className="w-5 h-5 text-accent" />;
      default:
        return <ShieldCheck className="w-5 h-5 text-ink-muted" />;
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/60 backdrop-blur-[2px] animate-in fade-in duration-200">
      <div className="bg-paper w-full max-w-2xl rounded-2xl shadow-2xl border border-line overflow-hidden flex flex-col max-h-[85vh] animate-in zoom-in-95 duration-200">
        {/* Modal Header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-line bg-counter/80">
          <div className="flex items-center gap-3">
            <div className="p-2 rounded-xl bg-accent-soft text-accent">
              <Bell className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-ink">All Notifications</h2>
              <p className="text-xs text-ink-muted">
                Stay updated on incoming WhatsApp orders and status events
              </p>
            </div>
          </div>

          <button
            onClick={() => setModalOpen(false)}
            className="p-1.5 rounded-lg text-ink-muted hover:text-ink hover:bg-counter transition-colors"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Action Toolbar & Filter Tabs */}
        <div className="flex flex-col sm:flex-row items-center justify-between gap-3 px-6 py-3 border-b border-line bg-paper">
          {/* Tabs */}
          <div className="flex items-center p-1 rounded-xl bg-counter border border-line/60">
            <button
              onClick={() => setActiveTab('all')}
              className={cn(
                'px-3 py-1 rounded-lg text-xs font-bold transition-all',
                activeTab === 'all'
                  ? 'bg-paper text-ink shadow-sm'
                  : 'text-ink-muted hover:text-ink'
              )}
            >
              All ({notifications.length})
            </button>
            <button
              onClick={() => setActiveTab('unread')}
              className={cn(
                'px-3 py-1 rounded-lg text-xs font-bold transition-all',
                activeTab === 'unread'
                  ? 'bg-paper text-ink shadow-sm'
                  : 'text-ink-muted hover:text-ink'
              )}
            >
              Unread ({unreadCount})
            </button>
          </div>

          {/* Action Buttons */}
          <div className="flex items-center gap-2">
            {unreadCount > 0 && (
              <Button
                variant="outline"
                size="sm"
                onClick={markAllAsRead}
                className="text-xs gap-1.5 h-8"
              >
                <CheckCheck className="w-3.5 h-3.5" />
                Mark all as read
              </Button>
            )}
            {notifications.length > 0 && (
              <Button
                variant="ghost"
                size="sm"
                onClick={clearAll}
                className="text-xs text-danger hover:text-danger hover:bg-danger-soft gap-1.5 h-8"
              >
                <Trash2 className="w-3.5 h-3.5" />
                Clear All
              </Button>
            )}
          </div>
        </div>

        {/* Notifications List */}
        <div className="flex-1 overflow-y-auto divide-y divide-line/60 p-2">
          {filtered.length === 0 ? (
            <div className="py-16 text-center">
              <Bell className="w-10 h-10 text-ink-muted mx-auto mb-2 opacity-50" />
              <p className="text-sm font-semibold text-ink">No notifications found</p>
              <p className="text-xs text-ink-muted mt-0.5">
                {activeTab === 'unread'
                  ? 'You have read all notifications!'
                  : 'Notifications will appear here when orders arrive.'}
              </p>
            </div>
          ) : (
            filtered.map((item) => (
              <button
                type="button"
                key={item.id}
                onClick={() => handleItemClick(item)}
                className={cn(
                  'w-full text-left p-4 rounded-xl flex items-start gap-3.5 cursor-pointer hover:bg-counter transition-colors my-1',
                  !item.read && 'bg-accent-soft/60 border border-line'
                )}
              >
                <span className="p-2.5 rounded-xl bg-counter border border-line/60 shrink-0 mt-0.5">
                  {renderIcon(item.type)}
                </span>

                <span className="flex-1 min-w-0 block">
                  <span className="flex items-center justify-between gap-2 mb-1">
                    <span className="font-bold text-sm text-ink truncate">
                      {item.title}
                    </span>
                    <span className="flex items-center gap-1 text-xs text-ink-muted font-medium shrink-0 tabular-nums">
                      <Clock className="w-3 h-3" />
                      {timeAgo(item.timestamp)}
                    </span>
                  </span>

                  <span className="block text-xs text-ink leading-relaxed">
                    {item.message}
                  </span>

                  <span className="flex items-center gap-3 mt-2">
                    {item.orderNumber && (
                      <span className="text-[11px] font-bold text-ink px-2 py-0.5 rounded bg-counter border border-line tabular-nums">
                        Order #{item.orderNumber}
                      </span>
                    )}
                    {item.total !== undefined && (
                      <span className="text-[11px] font-bold text-accent tabular-nums">
                        Total: {formatPKR(item.total)}
                      </span>
                    )}
                  </span>
                </span>

                {!item.read && (
                  <span className="w-2.5 h-2.5 rounded-full bg-accent shrink-0 mt-2" />
                )}
              </button>
            ))
          )}
        </div>
      </div>
    </div>
  );
}
