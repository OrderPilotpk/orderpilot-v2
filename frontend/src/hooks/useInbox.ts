import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { conversationsApi } from '../api/conversations.api';

export function useInbox() {
  const queryClient = useQueryClient();

  const conversationsQuery = useQuery({
    queryKey: ['conversations'],
    queryFn: conversationsApi.getConversations,
    refetchInterval: 3000,
  });

  const sendMessageMutation = useMutation({
    mutationFn: ({ conversationId, content, sender }: { conversationId: string; content: string; sender?: 'operator' | 'ai' }) =>
      conversationsApi.sendMessage(conversationId, content, sender),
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
    sendMessage: sendMessageMutation.mutateAsync,
    toggleTakeover: toggleTakeoverMutation.mutateAsync,
    markAsRead: markAsReadMutation.mutateAsync,
  };
}
