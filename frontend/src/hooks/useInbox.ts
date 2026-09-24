import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { conversationsApi } from '../api/conversations.api';

export function useInbox(options: { enabled?: boolean; polling?: boolean } = {}) {
  const queryClient = useQueryClient();

  const conversationsQuery = useQuery({
    queryKey: ['conversations'],
    queryFn: conversationsApi.getConversations,
    enabled: options.enabled ?? true,
    refetchInterval: options.polling ? 5000 : false,
  });

  const sendMessageMutation = useMutation({
    mutationFn: ({ conversationId, content, sender, image }: { conversationId: string; content: string; sender?: 'operator' | 'ai' | 'customer'; image?: File | null }) =>
      conversationsApi.sendMessage(conversationId, content, sender, image),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const createTestConversationMutation = useMutation({
    mutationFn: () => conversationsApi.createTestConversation(),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const takeoverMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.takeover(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const returnToAiMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.returnToAi(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const pauseAiMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.pauseAi(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const resumeAiMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.resumeAi(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const toggleTakeoverMutation = useMutation({
    mutationFn: ({ conversationId, takeover }: { conversationId: string; takeover: boolean }) =>
      conversationsApi.toggleTakeover(conversationId, takeover),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  const markAsReadMutation = useMutation({
    mutationFn: (conversationId: string) => conversationsApi.markAsRead(conversationId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['conversations'] });
    },
  });

  return {
    conversations: conversationsQuery.data ?? [],
    isLoading: conversationsQuery.isLoading,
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
  };
}
