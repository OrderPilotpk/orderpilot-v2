import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { ecommerceApi } from '../api/ecommerce.api';
import { Product, EcommerceOrder, EcommerceOrderStatus, PaymentStatus } from '../types';

export function useEcommerce() {
  const queryClient = useQueryClient();

  // Queries
  const productsQuery = useQuery({
    queryKey: ['ecommerce-products'],
    queryFn: ecommerceApi.getProducts,
  });

  const categoriesQuery = useQuery({
    queryKey: ['ecommerce-categories'],
    queryFn: ecommerceApi.getCategories,
  });

  const ordersQuery = useQuery({
    queryKey: ['ecommerce-orders'],
    queryFn: ecommerceApi.getOrders,
  });

  const analyticsQuery = useQuery({
    queryKey: ['ecommerce-analytics'],
    queryFn: () => ecommerceApi.getAnalytics('today'),
  });

  // Mutations - Products
  const createProductMutation = useMutation({
    mutationFn: (data: Omit<Product, 'id'>) => ecommerceApi.createProduct(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-products'] });
    },
  });

  const updateProductMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: Partial<Product> }) =>
      ecommerceApi.updateProduct(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-products'] });
    },
  });

  const deleteProductMutation = useMutation({
    mutationFn: (id: string) => ecommerceApi.deleteProduct(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-products'] });
    },
  });

  const bulkImportMutation = useMutation({
    mutationFn: (items: Omit<Product, 'id'>[]) => ecommerceApi.bulkImportProducts(items),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-products'] });
    },
  });

  // Mutations - Orders
  const updateOrderStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: EcommerceOrderStatus }) =>
      ecommerceApi.updateOrderStatus(id, status),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-orders'] });
      queryClient.invalidateQueries({ queryKey: ['ecommerce-analytics'] });
    },
  });

  const updateOrderPaymentStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: PaymentStatus }) =>
      ecommerceApi.updateOrderPaymentStatus(id, status),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-orders'] });
    },
  });

  const createOrderMutation = useMutation({
    mutationFn: (data: Omit<EcommerceOrder, 'id' | 'orderNumber'>) =>
      ecommerceApi.createOrder(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['ecommerce-orders'] });
      queryClient.invalidateQueries({ queryKey: ['ecommerce-analytics'] });
    },
  });

  return {
    products: productsQuery.data ?? [],
    categories: categoriesQuery.data ?? [],
    orders: ordersQuery.data ?? [],
    analytics: analyticsQuery.data,
    isLoading:
      productsQuery.isLoading || categoriesQuery.isLoading || ordersQuery.isLoading || analyticsQuery.isLoading,
    createProduct: createProductMutation.mutateAsync,
    updateProduct: updateProductMutation.mutateAsync,
    deleteProduct: deleteProductMutation.mutateAsync,
    bulkImportProducts: bulkImportMutation.mutateAsync,
    updateOrderStatus: updateOrderStatusMutation.mutateAsync,
    updateOrderPaymentStatus: updateOrderPaymentStatusMutation.mutateAsync,
    createOrder: createOrderMutation.mutateAsync,
  };
}
