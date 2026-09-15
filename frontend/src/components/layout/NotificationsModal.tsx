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
  const { orders } = useOrders();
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
      case 'payment_verification':
        return <Receipt className="w-5 h-5 text-amber-600" />;
      case 'order_received':
        return <ShoppingBag className="w-5 h-5 text-brand-primary" />;
      case 'order_updated':
        return <CheckCheck className="w-5 h-5 text-emerald-600" />;
      case 'whatsapp_status':
        return <MessageSquare className="w-5 h-5 text-emerald-500" />;
      default:
        return <ShieldCheck className="w-5 h-5 text-blue-500" />;
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-brand-navy/60 backdrop-blur-xs animate-in fade-in duration-200">
      <div className="bg-white w-full max-w-2xl rounded-2xl shadow-2xl border border-brand-border overflow-hidden flex flex-col max-h-[85vh] animate-in zoom-in-95 duration-200">
        {/* Modal Header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-brand-border bg-brand-bg/80">
          <div className="flex items-center gap-3">
            <div className="p-2 rounded-xl bg-brand-primary-light text-brand-primary">
              <Bell className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-brand-navy">All Notifications</h2>
              <p className="text-xs text-brand-muted">
                Stay updated on incoming WhatsApp orders and status events
              </p>
            </div>
          </div>

          <button
            onClick={() => setModalOpen(false)}
            className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-slate-200/60 transition-colors"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Action Toolbar & Filter Tabs */}
        <div className="flex flex-col sm:flex-row items-center justify-between gap-3 px-6 py-3 border-b border-brand-border bg-white">
          {/* Tabs */}
          <div className="flex items-center p-1 rounded-xl bg-slate-100 border border-brand-border/60">
            <button
              onClick={() => setActiveTab('all')}
              className={cn(
                'px-3 py-1 rounded-lg text-xs font-bold transition-all',
                activeTab === 'all'
                  ? 'bg-white text-brand-navy shadow-sm'
                  : 'text-brand-muted hover:text-brand-navy'
              )}
            >
              All ({notifications.length})
            </button>
            <button
              onClick={() => setActiveTab('unread')}
              className={cn(
                'px-3 py-1 rounded-lg text-xs font-bold transition-all',
                activeTab === 'unread'
                  ? 'bg-white text-brand-navy shadow-sm'
                  : 'text-brand-muted hover:text-brand-navy'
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
                className="text-xs text-status-danger hover:text-status-danger-text hover:bg-status-danger-bg gap-1.5 h-8"
              >
                <Trash2 className="w-3.5 h-3.5" />
                Clear All
              </Button>
            )}
          </div>
        </div>

        {/* Notifications List */}
        <div className="flex-1 overflow-y-auto divide-y divide-brand-border/60 p-2">
          {filtered.length === 0 ? (
            <div className="py-16 text-center">
              <Bell className="w-10 h-10 text-brand-muted mx-auto mb-2 opacity-50" />
              <p className="text-sm font-semibold text-brand-navy">No notifications found</p>
              <p className="text-xs text-brand-muted mt-0.5">
                {activeTab === 'unread'
                  ? 'You have read all notifications!'
                  : 'Notifications will appear here when orders arrive.'}
              </p>
            </div>
          ) : (
            filtered.map((item) => (
              <div
                key={item.id}
                onClick={() => handleItemClick(item)}
                className={cn(
                  'p-4 rounded-xl flex items-start gap-3.5 cursor-pointer hover:bg-slate-50 transition-colors my-1',
                  !item.read && 'bg-blue-50/50 border border-blue-100'
                )}
              >
                <div className="p-2.5 rounded-xl bg-slate-100 border border-brand-border/60 shrink-0 mt-0.5">
                  {renderIcon(item.type)}
                </div>

                <div className="flex-1 min-w-0">
                  <div className="flex items-center justify-between gap-2 mb-1">
                    <span className="font-bold text-sm text-brand-navy truncate">
                      {item.title}
                    </span>
                    <span className="flex items-center gap-1 text-xs text-brand-muted font-medium shrink-0">
                      <Clock className="w-3 h-3" />
                      {timeAgo(item.timestamp)}
                    </span>
                  </div>

                  <p className="text-xs text-brand-slate leading-relaxed">
                    {item.message}
                  </p>

                  <div className="flex items-center gap-3 mt-2">
                    {item.orderNumber && (
                      <span className="text-[11px] font-bold text-brand-navy px-2 py-0.5 rounded bg-slate-100 border border-brand-border">
                        Order #{item.orderNumber}
                      </span>
                    )}
                    {item.total !== undefined && (
                      <span className="text-[11px] font-bold text-brand-primary">
                        Total: {formatPKR(item.total)}
                      </span>
                    )}
                  </div>
                </div>

                {!item.read && (
                  <span className="w-2.5 h-2.5 rounded-full bg-brand-primary shrink-0 mt-2" />
                )}
              </div>
            ))
          )}
        </div>
      </div>
    </div>
  );
}
