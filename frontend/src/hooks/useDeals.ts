import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { dealsApi } from '../api/deals.api';
import { MenuDeal } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';
import { toast } from 'sonner';
import { patchCachedRow, restoreCachedLists } from '../lib/optimisticList';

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

  // The switch moves at once (the server flips the same way); a refused change goes back and says so.
  const toggleAvailabilityMutation = useMutation({
    mutationFn: (id: string) => dealsApi.toggleAvailability(id),
    onMutate: (id) => patchCachedRow<MenuDeal>(queryClient, ['menu-deals'], id, (row) => ({ ...row, is_available: !row.is_available })),
    onError: (error, _id, snapshot) => {
      restoreCachedLists(queryClient, snapshot);
      toast.error(error instanceof Error && error.message ? error.message : 'Could not change the deal. Try again.');
    },
    onSettled: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
    },
  });

  const groupsQuery = useQuery<string[]>({
    queryKey: ['menu-deal-groups', businessId],
    queryFn: () => dealsApi.getDealGroups(),
    staleTime: 10000,
  });

  const createGroupMutation = useMutation({
    mutationFn: (name: string) => dealsApi.createDealGroup(name),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deal-groups'] });
    },
  });

  const renameGroupMutation = useMutation({
    mutationFn: ({ oldGroup, newGroup }: { oldGroup: string; newGroup: string }) =>
      dealsApi.renameGroup(oldGroup, newGroup),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
      queryClient.invalidateQueries({ queryKey: ['menu-deal-groups'] });
    },
  });

  const deleteGroupMutation = useMutation({
    mutationFn: ({ groupName, deleteDeals }: { groupName: string; deleteDeals?: boolean }) =>
      dealsApi.deleteGroup(groupName, deleteDeals),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-deals'] });
      queryClient.invalidateQueries({ queryKey: ['menu-deal-groups'] });
    },
  });

  return {
    deals: dealsQuery.data || [],
    groups: groupsQuery.data || [],
    isLoading: dealsQuery.isLoading,
    isLoadingGroups: groupsQuery.isLoading,
    isError: dealsQuery.isError,
    error: dealsQuery.error,
    refetch: dealsQuery.refetch,
    createDealAsync: createMutation.mutateAsync,
    isCreating: createMutation.isPending,
    updateDealAsync: updateMutation.mutateAsync,
    isUpdating: updateMutation.isPending,
    deleteDealAsync: deleteMutation.mutateAsync,
    isDeleting: deleteMutation.isPending,
    bulkDeleteDeals: bulkDeleteMutation.mutateAsync,
    isBulkDeleting: bulkDeleteMutation.isPending,
    toggleAvailability: toggleAvailabilityMutation.mutate,
    createGroupAsync: createGroupMutation.mutateAsync,
    isCreatingGroup: createGroupMutation.isPending,
    renameGroupAsync: renameGroupMutation.mutateAsync,
    isRenamingGroup: renameGroupMutation.isPending,
    deleteGroupAsync: deleteGroupMutation.mutateAsync,
    isDeletingGroup: deleteGroupMutation.isPending,
  };
}
