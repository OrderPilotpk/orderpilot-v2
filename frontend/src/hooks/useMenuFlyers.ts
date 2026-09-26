import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { menuFlyersApi } from '../api/menuFlyers.api';
import { MenuFlyer } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';

export function useMenuFlyers() {
  const queryClient = useQueryClient();
  const businessId = useWorkspaceStore((s) => s.currentWorkspace?.id || '');

  const flyersQuery = useQuery<MenuFlyer[], Error>({
    queryKey: ['menu-flyers', businessId],
    queryFn: menuFlyersApi.getFlyers,
  });

  const uploadFlyerMutation = useMutation<MenuFlyer, Error, File>({
    mutationFn: (file: File) => menuFlyersApi.uploadFlyer(file),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-flyers'] });
    },
  });

  const deleteFlyerMutation = useMutation<void, Error, string>({
    mutationFn: (id: string) => menuFlyersApi.deleteFlyer(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['menu-flyers'] });
    },
  });

  return {
    flyers: flyersQuery.data ?? [],
    isLoading: flyersQuery.isLoading,
    isError: flyersQuery.isError,
    error: flyersQuery.error,
    uploadFlyer: uploadFlyerMutation.mutateAsync,
    isUploading: uploadFlyerMutation.isPending,
    deleteFlyer: deleteFlyerMutation.mutateAsync,
    isDeleting: deleteFlyerMutation.isPending,
  };
}
