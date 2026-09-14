import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { catalogApi } from '../api/catalog.api';
import { MenuItem } from '../types';

export function useCatalog() {
  const queryClient = useQueryClient();

  const menuQuery = useQuery({
    queryKey: ['menu-items'],
    queryFn: catalogApi.getMenuItems,
  });

  const categoriesQuery = useQuery({
    queryKey: ['menu-categories'],
    queryFn: catalogApi.getCategories,
  });

  const toggleAvailabilityMutation = useMutation({
    mutationFn: (id: string) => catalogApi.toggleAvailability(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const createItemMutation = useMutation({
    mutationFn: (item: Omit<MenuItem, 'id'>) => catalogApi.createMenuItem(item),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const updateItemMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: Partial<MenuItem> }) =>
      catalogApi.updateMenuItem(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const deleteItemMutation = useMutation({
    mutationFn: (id: string) => catalogApi.deleteMenuItem(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
    },
  });

  const bulkDeleteItemsMutation = useMutation({
    mutationFn: (ids: string[]) => catalogApi.bulkDeleteMenuItems(ids),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
    },
  });

  const bulkImportMutation = useMutation({
    mutationFn: (items: Omit<MenuItem, 'id'>[]) => catalogApi.bulkImportItems(items),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
    },
  });

  const createCategoryMutation = useMutation({
    mutationFn: (category: { name: string; description?: string }) => catalogApi.createCategory(category),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const updateCategoryMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: { name?: string; description?: string } }) =>
      catalogApi.updateCategory(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const deleteCategoryMutation = useMutation({
    mutationFn: (id: string) => catalogApi.deleteCategory(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const bulkDeleteCategoriesMutation = useMutation({
    mutationFn: (ids: string[]) => catalogApi.bulkDeleteCategories(ids),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  return {
    items: menuQuery.data ?? [],
    categories: categoriesQuery.data ?? [],
    isLoading: menuQuery.isLoading || categoriesQuery.isLoading,
    toggleAvailability: toggleAvailabilityMutation.mutate,
    createCategory: createCategoryMutation.mutateAsync,
    updateCategory: updateCategoryMutation.mutateAsync,
    deleteCategory: deleteCategoryMutation.mutateAsync,
    deleteCategoryAsync: deleteCategoryMutation.mutateAsync,
    bulkDeleteCategories: bulkDeleteCategoriesMutation.mutateAsync,
    createItem: createItemMutation.mutateAsync,
    updateItem: updateItemMutation.mutateAsync,
    deleteItem: deleteItemMutation.mutate,
    deleteItemAsync: deleteItemMutation.mutateAsync,
    bulkDeleteItems: bulkDeleteItemsMutation.mutateAsync,
    bulkImport: bulkImportMutation.mutateAsync,
    isDeletingItem: deleteItemMutation.isPending,
    isDeletingCategory: deleteCategoryMutation.isPending,
    isBulkDeletingItems: bulkDeleteItemsMutation.isPending,
    isBulkDeletingCategories: bulkDeleteCategoriesMutation.isPending,
  };
}
