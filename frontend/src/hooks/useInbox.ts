import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { conversationsApi, PaginationMeta } from '../api/conversations.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { ConversationFilter, ChatMessage } from '../types';

export function useInbox(options: {
  enabled?: boolean;
  polling?: boolean;
  /** Keep polling while the browser tab is in the background (for the alert popup). */
  pollInBackground?: boolean;
  page?: number;
  perPage?: number;
  search?: string;
  filter?: ConversationFilter;
} = {}) {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';
  const filter = options.filter || 'all';
  const page = options.page ?? 1;
  const perPage = options.perPage ?? 20;
  const search = (options.search || '').trim();

  const conversationsQuery = useQuery({
    queryKey: ['conversations', businessId, filter, page, perPage, search],
    queryFn: () =>
      conversationsApi.getPaginatedConversations({
        page,
        per_page: perPage,
        search: search || undefined,
        filter,
      }),
    enabled: options.enabled ?? true,
    refetchInterval: options.polling ? 5000 : false,
    refetchIntervalInBackground: Boolean(options.pollInBackground),
  });

  const sendMessageMutation = useMutation({
    mutationFn: ({
      conversationId,
      content,
      sender,
      image,
      clientMessageId,
    }: {
      conversationId: string;
      content: string;
      sender?: 'operator' | 'ai' | 'customer';
      image?: File | null;
      clientMessageId?: string;
    }) => conversationsApi.sendMessage(conversationId, content, sender, image, clientMessageId),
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
      queryClient.setQueriesData<ChatMessage[]>(
        { queryKey: ['conversation-messages', businessId, conversationId] },
        () => []
      );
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

  const pagination: PaginationMeta = conversationsQuery.data?.meta ?? {
    current_page: page,
    per_page: perPage,
    total: 0,
    last_page: 1,
  };

  return {
    conversations: conversationsQuery.data?.data ?? [],
    pagination,
    totalConversations: pagination.total,
    isLoading: conversationsQuery.isLoading,
    isFetching: conversationsQuery.isFetching,
    isError: conversationsQuery.isError,
    error: conversationsQuery.error,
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
    refetchInterval: options.polling ? 4000 : false,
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
    refetchInterval: options.polling ? 8000 : false,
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
    refetchInterval: options.polling ? 10000 : false,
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
