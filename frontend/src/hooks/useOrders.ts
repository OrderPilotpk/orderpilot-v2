import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { ordersApi } from '../api/orders.api';
import { Order, OrderStatus } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';

export function useOrders(options: {
  enabled?: boolean;
  pollingInterval?: number | false;
  limit?: number;
  status?: string;
  search?: string;
  page?: number;
} = {}) {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id;

  const ordersQuery = useQuery({
    queryKey: ['orders', businessId, options.limit, options.status, options.search, options.page],
    queryFn: () => ordersApi.getOrders({
      limit: options.limit,
      status: options.status,
      search: options.search,
      page: options.page,
    }),
    enabled: (options.enabled ?? true) && !!businessId,
    refetchInterval: options.pollingInterval ?? false,
  });

  const updateStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: OrderStatus }) =>
      ordersApi.updateOrderStatus(id, status),
    onMutate: async ({ id, status }) => {
      await queryClient.cancelQueries({ queryKey: ['orders', businessId] });
      const previousOrders = queryClient.getQueryData<Order[]>(['orders', businessId, options.limit]);

      if (previousOrders) {
        queryClient.setQueryData<Order[]>(
          ['orders', businessId, options.limit],
          previousOrders.map((o) => (o.id === id ? { ...o, status } : o))
        );
      }
      return { previousOrders };
    },
    onError: (_err, _variables, context) => {
      if (context?.previousOrders) {
        queryClient.setQueryData(['orders', businessId, options.limit], context.previousOrders);
      }
    },
    onSettled: () => {
      queryClient.invalidateQueries({ queryKey: ['orders', businessId] });
    },
  });

  const createOrderMutation = useMutation({
    mutationFn: (newOrder: Partial<Order>) => ordersApi.createOrder(newOrder),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
    },
  });

  const verifyPaymentMutation = useMutation({
    mutationFn: (id: string) => ordersApi.verifyPayment(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
    },
  });

  const rejectPaymentMutation = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason: string }) =>
      ordersApi.rejectPayment(id, reason),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
    },
  });

  const settleCashMutation = useMutation({
    mutationFn: (id: string) => ordersApi.settleCashPayment(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['orders', businessId] });
    },
  });

  return {
    orders: ordersQuery.data ?? [],
    isLoading: ordersQuery.isLoading,
    error: ordersQuery.error,
    refetch: ordersQuery.refetch,
    updateStatus: updateStatusMutation.mutate,
    updateStatusAsync: updateStatusMutation.mutateAsync,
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

