import { create } from 'zustand';
import { Order } from '../types';

export interface AppNotification {
  id: string;
  type: 'order_received' | 'order_updated' | 'whatsapp_status' | 'system';
  title: string;
  message: string;
  timestamp: string; // ISO string
  read: boolean;
  orderId?: string;
  orderNumber?: string;
  customerName?: string;
  total?: number;
}

interface NotificationState {
  notifications: AppNotification[];
  isModalOpen: boolean;
  addNotification: (notification: Omit<AppNotification, 'id' | 'timestamp' | 'read'>) => void;
  syncNotificationsFromOrders: (orders: Order[]) => void;
  markAsRead: (id: string) => void;
  markAllAsRead: () => void;
  clearAll: () => void;
  setModalOpen: (open: boolean) => void;
  getUnreadCount: () => number;
}

export const useNotificationStore = create<NotificationState>((set, get) => ({
  notifications: [], // No dummy notifications - strictly dynamic
  isModalOpen: false,

  addNotification: (newNotif) => {
    const item: AppNotification = {
      ...newNotif,
      id: `notif-${Date.now()}-${Math.random().toString(36).substring(2, 7)}`,
      timestamp: new Date().toISOString(),
      read: false,
    };
    set((state) => ({
      notifications: [item, ...state.notifications],
    }));
  },

  syncNotificationsFromOrders: (orders) => {
    if (!Array.isArray(orders)) return;

    set((state) => {
      // Map live orders into notifications
      const dynamicNotifs: AppNotification[] = orders.map((o) => {
        const cleanNumber = o.orderNumber.replace('#', '');
        const existing = state.notifications.find(
          (n) => n.orderId === o.id || n.orderNumber === cleanNumber
        );

        return {
          id: existing ? existing.id : `notif-ord-${o.id}`,
          type: o.status === 'new' ? 'order_received' : 'order_updated',
          title: o.status === 'new' ? 'New Order Received' : `Order ${o.status.toUpperCase()}`,
          message: `${o.customerName} placed order #${cleanNumber} for PKR ${o.total.toLocaleString()} via WhatsApp`,
          timestamp: o.createdAt || new Date().toISOString(),
          read: existing ? existing.read : false,
          orderId: o.id,
          orderNumber: cleanNumber,
          customerName: o.customerName,
          total: o.total,
        };
      });

      // Preserve non-order system notifications
      const systemNotifs = state.notifications.filter((n) => !n.orderId);

      // Merge and sort by timestamp descending
      const combined = [...dynamicNotifs, ...systemNotifs].sort(
        (a, b) => new Date(b.timestamp).getTime() - new Date(a.timestamp).getTime()
      );

      return { notifications: combined };
    });
  },

  markAsRead: (id) => {
    set((state) => ({
      notifications: state.notifications.map((n) =>
        n.id === id ? { ...n, read: true } : n
      ),
    }));
  },

  markAllAsRead: () => {
    set((state) => ({
      notifications: state.notifications.map((n) => ({ ...n, read: true })),
    }));
  },

  clearAll: () => {
    set({ notifications: [] });
  },

  setModalOpen: (open) => {
    set({ isModalOpen: open });
  },

  getUnreadCount: () => {
    return get().notifications.filter((n) => !n.read).length;
  },
}));
