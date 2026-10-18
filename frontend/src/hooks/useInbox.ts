import { useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { conversationsApi } from '../api/conversations.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { ConversationFilter } from '../types';

const isDocumentHidden = () => typeof document !== 'undefined' && document.visibilityState === 'hidden';

export const getAdaptivePollingInterval = (baseIntervalMs: number, pollingEnabled?: boolean): number | false => {
  if (!pollingEnabled) return false;
  return isDocumentHidden() ? false : baseIntervalMs;
};

export function useInbox(options: {
  enabled?: boolean;
  polling?: boolean;
  page?: number;
  search?: string;
  filter?: ConversationFilter;
} = {}) {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';
  const filter = options.filter || 'all';

  // F12: Immediate catch-up refetch when tab returns to visible state
  useEffect(() => {
    if (typeof document === 'undefined') return;
    const handleVisibilityChange = () => {
      if (document.visibilityState === 'visible' && options.polling) {
        queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
      }
    };
    document.addEventListener('visibilitychange', handleVisibilityChange);
    return () => document.removeEventListener('visibilitychange', handleVisibilityChange);
  }, [businessId, options.polling, queryClient]);

  const conversationsQuery = useQuery({
    queryKey: ['conversations', businessId, filter, options.page || 1, options.search || ''],
    queryFn: () =>
      conversationsApi.getConversations({
        page: options.page,
        search: options.search,
        filter: options.filter,
      }),
    enabled: options.enabled ?? true,
    refetchInterval: () => getAdaptivePollingInterval(5000, options.polling),
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
  });

  const sendMessageMutation = useMutation({
    mutationFn: ({
      conversationId,
      content,
      sender,
      image,
    }: {
      conversationId: string;
      content: string;
      sender?: 'operator' | 'ai' | 'customer';
      image?: File | null;
    }) => conversationsApi.sendMessage(conversationId, content, sender, image),
    onSuccess: (_, variables) => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
      queryClient.invalidateQueries({ queryKey: ['conversation-messages', businessId, variables.conversationId] });
      queryClient.invalidateQueries({ queryKey: ['active-order', businessId, variables.conversationId] });
    },
  });

  const createTestConversationMutation = useMutation({
    mutationFn: () => conversationsApi.createTestConversation(),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const takeoverMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.takeover(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const returnToAiMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.returnToAi(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const pauseAiMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.pauseAi(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const resumeAiMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.resumeAi(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const toggleTakeoverMutation = useMutation({
    mutationFn: ({ conversationId, takeover }: { conversationId: string; takeover: boolean }) =>
      conversationsApi.toggleTakeover(conversationId, takeover),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const markAsReadMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.markAsRead(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const markAsUnreadMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.markAsUnread(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const pinConversationMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.pinConversation(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const unpinConversationMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.unpinConversation(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const archiveConversationMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.archiveConversation(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const unarchiveConversationMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.unarchiveConversation(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const blockConversationMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.blockConversation(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const unblockConversationMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.unblockConversation(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
    },
  });

  const clearChatMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.clearChat(conversationId),
    onSuccess: (_, conversationId) => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
      queryClient.invalidateQueries({ queryKey: ['conversation-messages', businessId, conversationId] });
    },
  });

  const bulkDeleteMessagesMutation = useMutation({
    mutationFn: ({ conversationId, messageIds }: { conversationId: string; messageIds: string[] }) =>
      conversationsApi.bulkDeleteMessages(conversationId, messageIds),
    onSuccess: (_, variables) => {
      queryClient.invalidateQueries({ queryKey: ['conversations', businessId] });
      queryClient.invalidateQueries({ queryKey: ['conversation-messages', businessId, variables.conversationId] });
    },
  });

  return {
    conversations: conversationsQuery.data ?? [],
    isLoading: conversationsQuery.isLoading,
    refetch: conversationsQuery.refetch,
    createTestConversation: createTestConversationMutation.mutateAsync,
    isCreatingTest: createTestConversationMutation.isPending,
    sendMessage: sendMessageMutation.mutateAsync,
    isSending: sendMessageMutation.isPending,
    takeover: takeoverMutation.mutateAsync,
    returnToAi: returnToAiMutation.mutateAsync,
    pauseAi: pauseAiMutation.mutateAsync,
    resumeAi: resumeAiMutation.mutateAsync,
    toggleTakeover: toggleTakeoverMutation.mutateAsync,
    markAsRead: markAsReadMutation.mutateAsync,
    markAsUnread: markAsUnreadMutation.mutateAsync,
    pinConversation: pinConversationMutation.mutateAsync,
    unpinConversation: unpinConversationMutation.mutateAsync,
    archiveConversation: archiveConversationMutation.mutateAsync,
    unarchiveConversation: unarchiveConversationMutation.mutateAsync,
    blockConversation: blockConversationMutation.mutateAsync,
    unblockConversation: unblockConversationMutation.mutateAsync,
    clearChat: clearChatMutation.mutateAsync,
    bulkDeleteMessages: bulkDeleteMessagesMutation.mutateAsync,
  };
}

export function useConversationMessages(
  conversationId: string | null,
  options: { page?: number; perPage?: number; enabled?: boolean; polling?: boolean } = {}
) {
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  return useQuery({
    queryKey: ['conversation-messages', businessId, conversationId, options.page || 1],
    queryFn: () => {
      if (!conversationId) return Promise.resolve([]);
      return conversationsApi.getConversationMessages(conversationId, {
        page: options.page || 1,
        per_page: options.perPage || 50,
      });
    },
    enabled: Boolean(conversationId) && (options.enabled ?? true),
    refetchInterval: () => getAdaptivePollingInterval(4000, options.polling),
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
  });
}

export function useActiveOrder(conversationId: string | null, options: { enabled?: boolean; polling?: boolean } = {}) {
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  return useQuery({
    queryKey: ['active-order', businessId, conversationId],
    queryFn: () => {
      if (!conversationId) return Promise.resolve({ has_active_order: false, order: null });
      return conversationsApi.getActiveOrder(conversationId);
    },
    enabled: Boolean(conversationId) && (options.enabled ?? true),
    refetchInterval: () => getAdaptivePollingInterval(8000, options.polling),
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
  });
}

export function usePresence(conversationId: string | null, options: { enabled?: boolean; polling?: boolean } = {}) {
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  return useQuery({
    queryKey: ['presence', businessId, conversationId],
    queryFn: () => {
      if (!conversationId) return Promise.resolve({ presence: 'unsupported' as const, source: 'unknown' as const });
      return conversationsApi.getPresence(conversationId);
    },
    enabled: Boolean(conversationId) && (options.enabled ?? true),
    refetchInterval: () => getAdaptivePollingInterval(10000, options.polling),
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
  });
}

export function useProfilePicture(conversationId: string | null, options: { enabled?: boolean } = {}) {
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  return useQuery({
    queryKey: ['profile-picture', businessId, conversationId],
    queryFn: () => {
      if (!conversationId) return Promise.resolve({ profile_picture_url: null, source: 'none' as const });
      return conversationsApi.getProfilePicture(conversationId);
    },
    enabled: Boolean(conversationId) && (options.enabled ?? true),
    staleTime: 1000 * 60 * 30, // 30 minutes cache
  });
}
