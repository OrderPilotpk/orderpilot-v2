import { useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { ordersApi } from '../api/orders.api';
import { Order, OrderStatus } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';

/** Default size of the history part of an orders poll (matches the server default). */
export const DEFAULT_ORDERS_LIMIT = 100;

export function useOrders(options: {
  enabled?: boolean;
  pollingInterval?: number | false;
  /** Keep polling while the browser tab is in the background (for the alert popup, which must ring at once). */
  pollInBackground?: boolean;
  /** Interval while the tab is hidden (only with pollInBackground); defaults to pollingInterval. */
  backgroundPollingInterval?: number;
  limit?: number;
  status?: string;
  search?: string;
  page?: number;
  startDate?: string;
  endDate?: string;
} = {}) {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id;

  const [isVisible, setIsVisible] = useState(() =>
    typeof document !== 'undefined' ? document.visibilityState === 'visible' : true
  );

  // The server caps an unbounded list. Ask for a bounded page of history (default 100) and for every open order on top of
  // it, so the board never loses an active order and a poll never downloads the whole order history.
  const limit = options.page === undefined ? options.limit ?? DEFAULT_ORDERS_LIMIT : options.limit;
  const includeActive = options.page === undefined && (!options.status || options.status === 'all');

  const ordersQuery = useQuery({
    queryKey: ['orders', businessId, limit, options.status, options.search, options.page, options.startDate, options.endDate],
    queryFn: () =>
      ordersApi.getOrders({
        limit,
        includeActive,
        status: options.status,
        search: options.search,
        page: options.page,
        startDate: options.startDate,
        endDate: options.endDate,
      }),
    enabled: (options.enabled ?? true) && !!businessId,
    refetchInterval:
      options.pollingInterval === false
        ? false
        : isVisible
        ? options.pollingInterval ?? 3000
        : options.pollInBackground
        ? options.backgroundPollingInterval ?? options.pollingInterval ?? 3000
        : false,
    refetchIntervalInBackground: Boolean(options.pollInBackground),
    // Back on the tab: fetch once per list (TanStack dedupes across every hook reading it), whatever the global default says.
    refetchOnWindowFocus: 'always',
  });

  useEffect(() => {
    const handleVisibilityChange = () => setIsVisible(document.visibilityState === 'visible');
    document.addEventListener('visibilitychange', handleVisibilityChange);
    return () => {
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, []);

  const syncOrderCaches = (updatedOrder: Order) => {
    // 1. Authoritative single order cache
    queryClient.setQueryData(['order', updatedOrder.id], updatedOrder);

    // 2. Synchronize all order collection queries
    queryClient.setQueriesData<Order[]>({ queryKey: ['orders'] }, (old) => {
      if (!Array.isArray(old)) return old;
      return old.map((o) => (o.id === updatedOrder.id ? { ...o, ...updatedOrder } : o));
    });

    // 3. Invalidate to guarantee freshness across Orders and Kitchen
    queryClient.invalidateQueries({ queryKey: ['orders'] });
    queryClient.invalidateQueries({ queryKey: ['order', updatedOrder.id] });
    queryClient.invalidateQueries({ queryKey: ['kitchen-orders'] });
    queryClient.invalidateQueries({ queryKey: ['open-table-sessions'] });
  };

  const updateStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: OrderStatus }) =>
      ordersApi.updateOrderStatus(id, status),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
    onSettled: () => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
      queryClient.invalidateQueries({ queryKey: ['kitchen-orders'] });
      queryClient.invalidateQueries({ queryKey: ['open-table-sessions'] });
    },
  });

  const confirmOrderMutation = useMutation({
    mutationFn: (id: string) => ordersApi.confirmOrder(id),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const unconfirmOrderMutation = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason?: string }) =>
      ordersApi.unconfirmOrder(id, reason),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const startPreparingMutation = useMutation({
    mutationFn: (id: string) => ordersApi.startPreparing(id),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const markReadyMutation = useMutation({
    mutationFn: (id: string) => ordersApi.markReady(id),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const completeOrderMutation = useMutation({
    mutationFn: (id: string) => ordersApi.completeOrder(id),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const cancelOrderMutation = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason: string }) =>
      ordersApi.cancelOrder(id, reason),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const createOrderMutation = useMutation({
    mutationFn: (newOrder: Partial<Order>) => ordersApi.createOrder(newOrder),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
      queryClient.invalidateQueries({ queryKey: ['kitchen-orders'] });
      queryClient.invalidateQueries({ queryKey: ['open-table-sessions'] });
    },
  });

  const verifyPaymentMutation = useMutation({
    mutationFn: (id: string) => ordersApi.verifyPayment(id),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const rejectPaymentMutation = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason: string }) =>
      ordersApi.rejectPayment(id, reason),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  const settleCashMutation = useMutation({
    mutationFn: (id: string) => ordersApi.settleCashPayment(id),
    onSuccess: (updatedOrder) => {
      syncOrderCaches(updatedOrder);
    },
  });

  return {
    orders: ordersQuery.data ?? [],
    isLoading: ordersQuery.isLoading,
    error: ordersQuery.error,
    refetch: ordersQuery.refetch,

    // Legacy status update
    updateStatus: updateStatusMutation.mutate,
    updateStatusAsync: updateStatusMutation.mutateAsync,
    isUpdatingStatus: updateStatusMutation.isPending,

    // Explicit command actions
    confirmOrder: confirmOrderMutation.mutate,
    confirmOrderAsync: confirmOrderMutation.mutateAsync,
    isConfirmingOrder: confirmOrderMutation.isPending,

    unconfirmOrder: unconfirmOrderMutation.mutate,
    unconfirmOrderAsync: unconfirmOrderMutation.mutateAsync,
    isUnconfirmingOrder: unconfirmOrderMutation.isPending,

    startPreparing: startPreparingMutation.mutate,
    startPreparingAsync: startPreparingMutation.mutateAsync,
    isStartingPreparing: startPreparingMutation.isPending,

    markReady: markReadyMutation.mutate,
    markReadyAsync: markReadyMutation.mutateAsync,
    isMarkingReady: markReadyMutation.isPending,

    completeOrder: completeOrderMutation.mutate,
    completeOrderAsync: completeOrderMutation.mutateAsync,
    isCompletingOrder: completeOrderMutation.isPending,

    cancelOrder: cancelOrderMutation.mutate,
    cancelOrderAsync: cancelOrderMutation.mutateAsync,
    isCancellingOrder: cancelOrderMutation.isPending,

    createOrder: createOrderMutation.mutateAsync,
    isCreatingOrder: createOrderMutation.isPending,

    verifyPayment: verifyPaymentMutation.mutate,
    verifyPaymentAsync: verifyPaymentMutation.mutateAsync,
    isVerifyingPayment: verifyPaymentMutation.isPending,

    rejectPayment: rejectPaymentMutation.mutate,
    rejectPaymentAsync: rejectPaymentMutation.mutateAsync,
    isRejectingPayment: rejectPaymentMutation.isPending,

    settleCashPayment: settleCashMutation.mutateAsync,
    isSettlingCash: settleCashMutation.isPending,
  };
}
