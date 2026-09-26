import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { dealsApi } from '../api/deals.api';
import { MenuDeal } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';

export function useDeals() {
  const queryClient = useQueryClient();
  const businessId = useWorkspaceStore((s) => s.currentWorkspace?.id || '');

  const dealsQuery = useQuery<MenuDeal[]>({
    queryKey: ['menu-deals', businessId],
    queryFn: () => dealsApi.getDeals(),
    staleTime: 10000,
  });

  const createMutation = useMutation({
    mutationFn: (data: Partial<MenuDeal>) => dealsApi.createDeal(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const updateMutation = useMutation({
    mutationFn: ({ id, data }: { id: string; data: Partial<MenuDeal> }) => dealsApi.updateDeal(id, data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const deleteMutation = useMutation({
    mutationFn: (id: string) => dealsApi.deleteDeal(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const bulkDeleteMutation = useMutation({
    mutationFn: (ids: string[]) => dealsApi.bulkDeleteDeals(ids),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const toggleAvailabilityMutation = useMutation({
    mutationFn: (id: string) => dealsApi.toggleAvailability(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const renameGroupMutation = useMutation({
    mutationFn: ({ oldGroup, newGroup }: { oldGroup: string; newGroup: string }) =>
      dealsApi.renameGroup(oldGroup, newGroup),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const deleteGroupMutation = useMutation({
    mutationFn: ({ groupName, deleteDeals }: { groupName: string; deleteDeals?: boolean }) =>
      dealsApi.deleteGroup(groupName, deleteDeals),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  return {
    deals: dealsQuery.data || [],
    isLoading: dealsQuery.isLoading,
    createDealAsync: createMutation.mutateAsync,
    isCreating: createMutation.isPending,
    updateDealAsync: updateMutation.mutateAsync,
    isUpdating: updateMutation.isPending,
    deleteDealAsync: deleteMutation.mutateAsync,
    isDeleting: deleteMutation.isPending,
    bulkDeleteDeals: bulkDeleteMutation.mutateAsync,
    isBulkDeleting: bulkDeleteMutation.isPending,
    toggleAvailability: toggleAvailabilityMutation.mutate,
    renameGroupAsync: renameGroupMutation.mutateAsync,
    isRenamingGroup: renameGroupMutation.isPending,
    deleteGroupAsync: deleteGroupMutation.mutateAsync,
    isDeletingGroup: deleteGroupMutation.isPending,
  };
}
