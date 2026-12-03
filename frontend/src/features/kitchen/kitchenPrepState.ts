import { useCallback, useEffect, useState } from 'react';
import type { KitchenOrderItem } from '../../api/kitchen.api';

export interface KitchenTicketLike {
  id: string;
  status: string;
  items: KitchenOrderItem[];
}

export interface AllDayItemSummary {
  key: string;
  name: string;
  variant: string | null;
  remaining: number;
  total: number;
}

const STORAGE_PREFIX = 'orderpilot_kitchen_prep:';

function readStoredMap(storageKey: string): Record<string, string[]> {
  if (typeof window === 'undefined' || typeof window.localStorage?.getItem !== 'function') {
    return {};
  }
  try {
    const raw = window.localStorage.getItem(storageKey);
    if (!raw) return {};
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

function writeStoredMap(storageKey: string, map: Record<string, string[]>) {
  if (typeof window === 'undefined' || typeof window.localStorage?.setItem !== 'function') {
    return;
  }
  try {
    window.localStorage.setItem(storageKey, JSON.stringify(map));
  } catch {
    // Ignore storage quota errors in restricted environments.
  }
}

/**
 * Tracks per-item kitchen prep checkmarks by order ID and persists them across 3s polling refreshes.
 * Automatically clears checked items once a ticket reaches Ready or leaves active preparation.
 */
export function useKitchenPrepChecklist(scopeId: string | undefined, orders: KitchenTicketLike[]) {
  const storageKey = `${STORAGE_PREFIX}${scopeId || 'default'}`;
  const [checkedByOrder, setCheckedByOrder] = useState<Record<string, string[]>>(() =>
    readStoredMap(storageKey),
  );

  useEffect(() => {
    setCheckedByOrder(readStoredMap(storageKey));
  }, [storageKey]);

  useEffect(() => {
    if (orders.length === 0) return;
    const activeIds = new Set(
      orders
        .filter((o) => o.status === 'confirmed' || o.status === 'preparing')
        .map((o) => o.id),
    );
    setCheckedByOrder((prev) => {
      let changed = false;
      const next: Record<string, string[]> = {};
      for (const [orderId, ids] of Object.entries(prev)) {
        if (activeIds.has(orderId) && ids.length > 0) {
          next[orderId] = ids;
        } else {
          changed = true;
        }
      }
      if (changed) writeStoredMap(storageKey, next);
      return changed ? next : prev;
    });
  }, [orders, storageKey]);

  const toggleItem = useCallback(
    (orderId: string, itemId: string) => {
      setCheckedByOrder((prev) => {
        const current = prev[orderId] ?? [];
        const exists = current.includes(itemId);
        const updated = exists ? current.filter((id) => id !== itemId) : [...current, itemId];
        const next = { ...prev };
        if (updated.length > 0) {
          next[orderId] = updated;
        } else {
          delete next[orderId];
        }
        writeStoredMap(storageKey, next);
        return next;
      });
    },
    [storageKey],
  );

  return { checkedByOrder, toggleItem };
}

/** Aggregates quantities across Confirmed + Preparing tickets for the All-Day grill/prep summary bar. */
export function computeAllDayItems(
  orders: KitchenTicketLike[],
  checkedByOrder: Record<string, string[]>,
): AllDayItemSummary[] {
  const byDish = new Map<string, AllDayItemSummary>();

  for (const order of orders) {
    if (order.status !== 'confirmed' && order.status !== 'preparing') continue;
    const checked = new Set(checkedByOrder[order.id] ?? []);
    for (const item of order.items) {
      const variant = item.variant?.trim() || null;
      const key = `${item.name.trim().toLowerCase()}::${(variant || '').toLowerCase()}`;
      const qty = Math.max(1, Number(item.quantity) || 1);
      const existing = byDish.get(key) ?? {
        key,
        name: item.name,
        variant,
        remaining: 0,
        total: 0,
      };
      existing.total += qty;
      if (!checked.has(item.id)) {
        existing.remaining += qty;
      }
      byDish.set(key, existing);
    }
  }

  return Array.from(byDish.values()).sort((a, b) => {
    if (b.remaining !== a.remaining) return b.remaining - a.remaining;
    return b.total - a.total;
  });
}

/** Short unobtrusive beep when new confirmed tickets enter the board with sound enabled. */
export function playNewTicketChime() {
  if (typeof AudioContext === 'undefined') return;
  try {
    const audio = new AudioContext();
    const osc = audio.createOscillator();
    osc.connect(audio.destination);
    osc.start();
    osc.stop(audio.currentTime + 0.12);
  } catch {
    // Ignore browser autoplay restrictions until user interacts.
  }
}
