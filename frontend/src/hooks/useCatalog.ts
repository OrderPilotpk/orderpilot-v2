import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { catalogApi } from '../api/catalog.api';
import { MenuItem } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';
import { toast } from 'sonner';
import { patchCachedRow, restoreCachedLists } from '../lib/optimisticList';

// One shared empty array per kind. `data ?? []` would build a NEW array on every render while the data is loading or failed, and
// MenuItemForm re-runs its reset effect (which sets state) whenever `categories` or `items` change identity: a render loop.
const NO_ITEMS: MenuItem[] = [];
type CategoryList = Awaited<ReturnType<typeof catalogApi.getCategories>>;
const NO_CATEGORIES: CategoryList = [];

export function useCatalog() {
  const queryClient = useQueryClient();
  const businessId = useWorkspaceStore((s) => s.currentWorkspace?.id || '');

  const menuQuery = useQuery({
    queryKey: ['menu-items', businessId],
    queryFn: catalogApi.getMenuItems,
  });

  const categoriesQuery = useQuery({
    queryKey: ['menu-categories', businessId],
    queryFn: catalogApi.getCategories,
  });

  // The switch moves at once; a refused change goes back and says so (it used to jump back silently after the round trip).
  const toggleAvailabilityMutation = useMutation({
    mutationFn: ({ id, isAvailable }: { id: string; isAvailable?: boolean }) =>
      catalogApi.toggleAvailability(id, isAvailable),
    onMutate: ({ id, isAvailable }) =>
      patchCachedRow<MenuItem>(queryClient, ['menu-items'], id, (row) => ({ ...row, isAvailable: isAvailable ?? !row.isAvailable })),
    onError: (error, _vars, snapshot) => {
      restoreCachedLists(queryClient, snapshot);
      toast.error(error instanceof Error && error.message ? error.message : 'Could not change the dish. Try again.');
    },
    onSettled: () => {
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
    items: menuQuery.data ?? NO_ITEMS,
    categories: categoriesQuery.data ?? NO_CATEGORIES,
    isLoading: menuQuery.isLoading || categoriesQuery.isLoading,
    isError: menuQuery.isError || categoriesQuery.isError,
    error: menuQuery.error || categoriesQuery.error,
    refetch: () => {
      menuQuery.refetch();
      categoriesQuery.refetch();
    },
    toggleAvailability: (id: string, isAvailable?: boolean) =>
      toggleAvailabilityMutation.mutate({ id, isAvailable }),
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
    isCreatingItem: createItemMutation.isPending,
    isUpdatingItem: updateItemMutation.isPending,
    isDeletingItem: deleteItemMutation.isPending,
    isDeletingCategory: deleteCategoryMutation.isPending,
    isBulkDeletingItems: bulkDeleteItemsMutation.isPending,
    isBulkDeletingCategories: bulkDeleteCategoriesMutation.isPending,
  };
}
