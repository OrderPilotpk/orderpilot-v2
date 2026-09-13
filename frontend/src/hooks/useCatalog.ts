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
    },
  });

  const bulkImportMutation = useMutation({
    mutationFn: (items: Omit<MenuItem, 'id'>[]) => catalogApi.bulkImportItems(items),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-items'] });
    },
  });

  const createCategoryMutation = useMutation({
    mutationFn: (category: { name: string; description?: string }) => catalogApi.createCategory(category),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-categories'] });
    },
  });

  return {
    items: menuQuery.data ?? [],
    categories: categoriesQuery.data ?? [],
    isLoading: menuQuery.isLoading || categoriesQuery.isLoading,
    toggleAvailability: toggleAvailabilityMutation.mutate,
    createCategory: createCategoryMutation.mutateAsync,
    createItem: createItemMutation.mutateAsync,
    updateItem: updateItemMutation.mutateAsync,
    deleteItem: deleteItemMutation.mutateAsync,
    bulkImport: bulkImportMutation.mutateAsync,
  };
}
