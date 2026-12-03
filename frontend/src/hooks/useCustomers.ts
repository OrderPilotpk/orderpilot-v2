import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { customersApi, CustomersQueryOptions } from '../api/customers.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { Customer } from '../types';

export function useCustomers(options: CustomersQueryOptions & { enabled?: boolean } = {}) {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  const queryKey = [
    'customers',
    businessId,
    {
      page: options.page ?? 1,
      perPage: options.perPage ?? 20,
      search: options.search ?? '',
      filter: options.filter ?? 'all',
      channel: options.channel ?? 'all',
      orderType: options.orderType ?? 'all',
      startDate: options.startDate ?? null,
      endDate: options.endDate ?? null,
      sort: options.sort ?? 'last_active',
    },
  ];

  const customersQuery = useQuery({
    queryKey,
    queryFn: () =>
      customersApi.getCustomers({
        page: options.page,
        perPage: options.perPage,
        search: options.search,
        filter: options.filter,
        channel: options.channel,
        orderType: options.orderType,
        startDate: options.startDate,
        endDate: options.endDate,
        sort: options.sort,
      }),
    enabled: options.enabled ?? true,
    staleTime: 30000,
  });

  const updateCustomerMutation = useMutation({
    mutationFn: ({ id, data }: { id: string; data: Partial<Customer> }) =>
      customersApi.updateCustomer(id, data),
    onSuccess: (updatedCustomer) => {
      queryClient.invalidateQueries({ queryKey: ['customers', businessId] });
      queryClient.setQueryData<Customer | undefined>(
        ['customer', businessId, updatedCustomer.id],
        (old) => {
          if (!old || old.id !== updatedCustomer.id) return updatedCustomer;
          return {
            ...old,
            ...updatedCustomer,
            recentOrders: updatedCustomer.recentOrders !== undefined ? updatedCustomer.recentOrders : old.recentOrders,
          };
        }
      );
    },
  });

  const updateNotesMutation = useMutation({
    mutationFn: ({ id, notes }: { id: string; notes: string }) =>
      customersApi.updateCustomerNotes(id, notes),
    onSuccess: (updatedCustomer) => {
      queryClient.invalidateQueries({ queryKey: ['customers', businessId] });
      queryClient.setQueryData<Customer | undefined>(
        ['customer', businessId, updatedCustomer.id],
        (old) => {
          if (!old || old.id !== updatedCustomer.id) return updatedCustomer;
          return {
            ...old,
            ...updatedCustomer,
            recentOrders: updatedCustomer.recentOrders !== undefined ? updatedCustomer.recentOrders : old.recentOrders,
          };
        }
      );
    },
  });

  return {
    customers: customersQuery.data?.data ?? [],
    total: customersQuery.data?.meta?.total ?? 0,
    segmentCounts: customersQuery.data?.meta?.segment_counts,
    currentPage: customersQuery.data?.meta?.current_page ?? 1,
    lastPage: customersQuery.data?.meta?.last_page ?? 1,
    perPage: customersQuery.data?.meta?.per_page ?? (options.perPage ?? 20),
    isLoading: customersQuery.isLoading,
    isFetching: customersQuery.isFetching,
    isError: customersQuery.isError,
    error: customersQuery.error,
    refetch: customersQuery.refetch,
    updateCustomer: updateCustomerMutation.mutateAsync,
    isUpdating: updateCustomerMutation.isPending || updateNotesMutation.isPending,
    updateNotes: updateNotesMutation.mutateAsync,
  };
}

export function useCustomerDetail(customerId: string | null, options: { enabled?: boolean } = {}) {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  const customerQuery = useQuery({
    queryKey: ['customer', businessId, customerId],
    queryFn: () => customersApi.getCustomerById(customerId!),
    enabled: Boolean(customerId && (options.enabled ?? true)),
    staleTime: 10000,
  });

  const updateCustomerMutation = useMutation({
    mutationFn: (data: Partial<Customer>) =>
      customersApi.updateCustomer(customerId!, data),
    onSuccess: (updatedCustomer) => {
      queryClient.setQueryData<Customer | undefined>(
        ['customer', businessId, customerId],
        (old) => {
          if (!old || old.id !== updatedCustomer.id) return updatedCustomer;
          return {
            ...old,
            ...updatedCustomer,
            recentOrders: updatedCustomer.recentOrders !== undefined ? updatedCustomer.recentOrders : old.recentOrders,
          };
        }
      );
      queryClient.invalidateQueries({ queryKey: ['customers', businessId] });
    },
  });

  const updateNotesMutation = useMutation({
    mutationFn: (notes: string) =>
      customersApi.updateCustomerNotes(customerId!, notes),
    onSuccess: (updatedCustomer) => {
      queryClient.setQueryData<Customer | undefined>(
        ['customer', businessId, customerId],
        (old) => {
          if (!old || old.id !== updatedCustomer.id) return updatedCustomer;
          return {
            ...old,
            ...updatedCustomer,
            recentOrders: updatedCustomer.recentOrders !== undefined ? updatedCustomer.recentOrders : old.recentOrders,
          };
        }
      );
      queryClient.invalidateQueries({ queryKey: ['customers', businessId] });
    },
  });

  return {
    customer: customerQuery.data,
    isLoading: customerQuery.isLoading,
    isFetching: customerQuery.isFetching,
    isError: customerQuery.isError,
    error: customerQuery.error,
    refetch: customerQuery.refetch,
    updateCustomer: updateCustomerMutation.mutateAsync,
    isUpdating: updateCustomerMutation.isPending || updateNotesMutation.isPending,
    updateNotes: updateNotesMutation.mutateAsync,
  };
}
