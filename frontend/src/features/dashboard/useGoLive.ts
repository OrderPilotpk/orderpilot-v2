import { useCallback, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { catalogApi } from '../../api/catalog.api';
import { workspaceApi } from '../../api/workspace.api';
import { tableOrderingLock } from '../../lib/tableOrderingState';
import { buildGoLive, type GoLiveSummary } from './goLive';

const storageKey = (businessId: string) => `orderpilot.golive.hidden.${businessId}`;

function readHidden(businessId: string): boolean {
  try {
    return window.localStorage.getItem(storageKey(businessId)) === '1';
  } catch {
    return false;
  }
}

interface UseGoLiveOptions {
  businessId: string | undefined;
  /** Only owners and managers set a restaurant up; for everyone else nothing is fetched and nothing is shown. */
  enabled: boolean;
  whatsappConnected: boolean;
  /** False when the plan has no WhatsApp: the step is left out. */
  whatsappInPlan?: boolean;
  /** False when the plan has no public page: the first-order step no longer points at a store link. */
  storefrontInPlan?: boolean;
  dineInEnabled: boolean;
  /** Orders already loaded by the Home screen: null while they are still loading or failed. */
  orderCount: number | null;
  /** True while those orders are still loading (a failure is not loading). */
  ordersLoading?: boolean;
}

export interface GoLiveState {
  summary: GoLiveSummary;
  /** True when the card should be on screen: set up is not finished, the numbers are known and the owner has not hidden it. */
  visible: boolean;
  /** True while the card may still appear (its numbers are being fetched for the first time). */
  pending: boolean;
  hide: () => void;
}

/** Works out the get-live checklist and remembers, per restaurant and per browser, that the owner hid it. */
export function useGoLive({ businessId, enabled, whatsappConnected, whatsappInPlan = true, storefrontInPlan = true, dineInEnabled, orderCount, ordersLoading = false }: UseGoLiveOptions): GoLiveState {
  const [hidden, setHidden] = useState(() => (businessId ? readHidden(businessId) : false));
  const active = Boolean(enabled && businessId && !hidden);

  const menu = useQuery({
    queryKey: ['golive-menu-count', businessId],
    queryFn: async () => (await catalogApi.getMenuItems()).length,
    enabled: active,
    staleTime: 60_000,
    retry: false,
  });

  const tables = useQuery({
    queryKey: ['golive-table-count', businessId],
    queryFn: async () => {
      const settings = await workspaceApi.getTableOrderingSettings();

      // A restaurant whose plan refuses table ordering has no table step: null leaves it out of the checklist (no dead "Make a QR code").
      if (tableOrderingLock(settings).locked) return null;

      return Array.isArray(settings?.tables) ? settings.tables.length : 0;
    },
    enabled: active && dineInEnabled,
    staleTime: 60_000,
    retry: false,
  });

  const summary = buildGoLive({
    menuItemCount: menu.data ?? null,
    whatsappConnected,
    whatsappInPlan,
    storefrontInPlan,
    orderCount,
    tableCount: tables.data ?? null,
    dineInEnabled,
  });

  const hide = useCallback(() => {
    if (businessId) {
      try {
        window.localStorage.setItem(storageKey(businessId), '1');
      } catch {
        // Private mode: the card simply comes back next time.
      }
    }
    setHidden(true);
  }, [businessId]);

  const pending = active && !summary.ready && (menu.isLoading || tables.isLoading || ordersLoading);

  return { summary, visible: active && summary.ready && !summary.complete, pending, hide };
}
