import { create } from 'zustand';
import { Order } from '../types';

export interface AppNotification {
  id: string;
  type: 'order_received' | 'order_updated' | 'whatsapp_status' | 'system' | 'payment_verification';
  title: string;
  message: string;
  timestamp: string; // ISO string
  read: boolean;
  orderId?: string;
  orderNumber?: string;
  customerName?: string;
  total?: number;
}

interface StoredNotificationData {
  notifications: AppNotification[];
  readNotificationIds: string[];
  clearedOrderMap: Record<string, string>;
}

const STORAGE_KEY = 'orderpilot_notifications_store';

const loadFromStorage = (): StoredNotificationData => {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return { notifications: [], readNotificationIds: [], clearedOrderMap: {} };
    }
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) {
      return { notifications: [], readNotificationIds: [], clearedOrderMap: {} };
    }
    const parsed = JSON.parse(raw);
    return {
      notifications: Array.isArray(parsed.notifications) ? parsed.notifications : [],
      readNotificationIds: Array.isArray(parsed.readNotificationIds) ? parsed.readNotificationIds : [],
      clearedOrderMap: parsed.clearedOrderMap && typeof parsed.clearedOrderMap === 'object' ? parsed.clearedOrderMap : {},
    };
  } catch {
    return { notifications: [], readNotificationIds: [], clearedOrderMap: {} };
  }
};

const saveToStorage = (data: StoredNotificationData) => {
  try {
    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
    }
  } catch {
    // ignore quota/security exceptions in restricted browser environments
  }
};

interface NotificationState {
  notifications: AppNotification[];
  readNotificationIds: string[];
  clearedOrderMap: Record<string, string>;
  isModalOpen: boolean;
  addNotification: (notification: Omit<AppNotification, 'id' | 'timestamp' | 'read'>) => void;
  syncNotificationsFromOrders: (orders: Order[]) => void;
  markAsRead: (id: string) => void;
  markAllAsRead: () => void;
  clearAll: () => void;
  setModalOpen: (open: boolean) => void;
  getUnreadCount: () => number;
  resetStore: () => void;
}

const initialData = loadFromStorage();

export const useNotificationStore = create<NotificationState>((set, get) => ({
  notifications: initialData.notifications,
  readNotificationIds: initialData.readNotificationIds,
  clearedOrderMap: initialData.clearedOrderMap,
  isModalOpen: false,

  addNotification: (newNotif) => {
    const item: AppNotification = {
      ...newNotif,
      id: `notif-${Date.now()}-${Math.random().toString(36).substring(2, 7)}`,
      timestamp: new Date().toISOString(),
      read: false,
    };
    set((state) => {
      const updated = [item, ...state.notifications];
      saveToStorage({
        notifications: updated,
        readNotificationIds: state.readNotificationIds,
        clearedOrderMap: state.clearedOrderMap,
      });
      return { notifications: updated };
    });
  },

  syncNotificationsFromOrders: (orders) => {
    if (!Array.isArray(orders)) return;

    set((state) => {
      // Map live orders into notifications (suppressing notifications for silent awaiting_receipt status)
      const dynamicNotifs: AppNotification[] = orders
        .filter((o) => {
          if (o.paymentStatus === 'awaiting_receipt') return false;

          const isVerificationPending = o.paymentStatus === 'verification_pending';
          const notifType: AppNotification['type'] = isVerificationPending
            ? 'payment_verification'
            : o.status === 'new'
            ? 'order_received'
            : 'order_updated';

          const notifTitle = isVerificationPending
            ? 'Payment Verification Required'
            : o.status === 'new'
            ? 'New Order Received'
            : `Order ${o.status.toUpperCase()}`;

          const eventSig = `${notifType}_${notifTitle}`;

          // If this exact order status event was cleared by user, do not resurrect it
          if (state.clearedOrderMap[o.id] === eventSig) {
            return false;
          }

          return true;
        })
        .map((o) => {
          const cleanNumber = o.orderNumber.replace('#', '');
          const notifId = `notif-ord-${o.id}`;

          const existing = state.notifications.find(
            (n) => n.orderId === o.id || n.orderNumber === cleanNumber || n.id === notifId
          );

          const isVerificationPending = o.paymentStatus === 'verification_pending';

          const notifType: AppNotification['type'] = isVerificationPending
            ? 'payment_verification'
            : o.status === 'new'
            ? 'order_received'
            : 'order_updated';

          const notifTitle = isVerificationPending
            ? 'Payment Verification Required'
            : o.status === 'new'
            ? 'New Order Received'
            : `Order ${o.status.toUpperCase()}`;

          const notifMessage = isVerificationPending
            ? `${cleanNumber} • ${o.customerName} • PKR ${o.total.toLocaleString()} • Receipt ready to review`
            : `${o.customerName} placed order #${cleanNumber} for PKR ${o.total.toLocaleString()} via WhatsApp`;

          // Determine read state from existing in-memory notification or persisted read IDs
          const isRead = existing
            ? existing.read
            : (state.readNotificationIds.includes(notifId) ||
               state.readNotificationIds.includes(o.id) ||
               state.readNotificationIds.includes(cleanNumber));

          return {
            id: existing ? existing.id : notifId,
            type: notifType,
            title: notifTitle,
            message: notifMessage,
            timestamp: o.createdAt || new Date().toISOString(),
            read: Boolean(isRead),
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

      // Prevent infinite re-render loops if notifications array contents haven't changed
      if (
        combined.length === state.notifications.length &&
        combined.every(
          (n, i) =>
            n.id === state.notifications[i]?.id &&
            n.read === state.notifications[i]?.read &&
            n.title === state.notifications[i]?.title &&
            n.message === state.notifications[i]?.message &&
            n.timestamp === state.notifications[i]?.timestamp
        )
      ) {
        return state;
      }

      saveToStorage({
        notifications: combined,
        readNotificationIds: state.readNotificationIds,
        clearedOrderMap: state.clearedOrderMap,
      });

      return { notifications: combined };
    });
  },

  markAsRead: (id) => {
    set((state) => {
      const target = state.notifications.find((n) => n.id === id);
      const readSet = new Set(state.readNotificationIds);
      readSet.add(id);
      if (target?.orderId) readSet.add(target.orderId);
      if (target?.orderNumber) readSet.add(target.orderNumber);

      const newReadIds = Array.from(readSet);
      const updated = state.notifications.map((n) =>
        n.id === id ? { ...n, read: true } : n
      );

      saveToStorage({
        notifications: updated,
        readNotificationIds: newReadIds,
        clearedOrderMap: state.clearedOrderMap,
      });

      return {
        notifications: updated,
        readNotificationIds: newReadIds,
      };
    });
  },

  markAllAsRead: () => {
    set((state) => {
      const readSet = new Set(state.readNotificationIds);
      state.notifications.forEach((n) => {
        readSet.add(n.id);
        if (n.orderId) readSet.add(n.orderId);
        if (n.orderNumber) readSet.add(n.orderNumber);
      });

      const newReadIds = Array.from(readSet);
      const updated = state.notifications.map((n) => ({ ...n, read: true }));

      saveToStorage({
        notifications: updated,
        readNotificationIds: newReadIds,
        clearedOrderMap: state.clearedOrderMap,
      });

      return {
        notifications: updated,
        readNotificationIds: newReadIds,
      };
    });
  },

  clearAll: () => {
    set((state) => {
      // If already empty, reset clearedOrderMap so testing or fresh reset is completely clean
      if (state.notifications.length === 0) {
        saveToStorage({
          notifications: [],
          readNotificationIds: state.readNotificationIds,
          clearedOrderMap: {},
        });
        return {
          notifications: [],
          clearedOrderMap: {},
        };
      }

      // Record current notifications as cleared so they are not resurrected on refresh
      const clearedMap: Record<string, string> = { ...state.clearedOrderMap };
      state.notifications.forEach((n) => {
        if (n.orderId) {
          clearedMap[n.orderId] = `${n.type}_${n.title}`;
        }
      });

      saveToStorage({
        notifications: [],
        readNotificationIds: state.readNotificationIds,
        clearedOrderMap: clearedMap,
      });

      return {
        notifications: [],
        clearedOrderMap: clearedMap,
      };
    });
  },

  setModalOpen: (open) => {
    set({ isModalOpen: open });
  },

  getUnreadCount: () => {
    return get().notifications.filter((n) => !n.read).length;
  },

  resetStore: () => {
    saveToStorage({
      notifications: [],
      readNotificationIds: [],
      clearedOrderMap: {},
    });
    set({
      notifications: [],
      readNotificationIds: [],
      clearedOrderMap: {},
    });
  },
}));
