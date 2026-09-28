import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { knowledgeApi } from '../api/knowledge.api';
import { FAQItem } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';

export function useKnowledge() {
  const queryClient = useQueryClient();
  const businessId = useWorkspaceStore((s) => s.currentWorkspace?.id);

  const faqsQuery = useQuery({
    queryKey: ['knowledge-faqs', businessId],
    queryFn: knowledgeApi.getFAQs,
    enabled: Boolean(businessId),
  });

  const createFAQMutation = useMutation({
    mutationFn: (faq: Omit<FAQItem, 'id' | 'aiUsageCount'>) => knowledgeApi.createFAQ(faq),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs', businessId] });
    },
  });

  const updateFAQMutation = useMutation({
    mutationFn: ({ id, faq }: { id: string; faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>> }) =>
      knowledgeApi.updateFAQ(id, faq),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs', businessId] });
    },
  });

  const deleteFAQMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.deleteFAQ(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs', businessId] });
    },
  });

  // Sources Query & Mutations
  const sourcesQuery = useQuery({
    queryKey: ['knowledge-sources', businessId],
    queryFn: knowledgeApi.getSources,
    enabled: Boolean(businessId),
    refetchInterval: 4000, // Poll while indexing; global background polling is disabled.
  });

  const syncWebsiteMutation = useMutation({
    mutationFn: ({ url, name, content }: { url: string; name?: string; content?: string }) =>
      knowledgeApi.syncWebsite(url, name, content),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources', businessId] });
    },
  });

  const resyncSourceMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.resyncSource(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources', businessId] });
    },
  });

  const deleteSourceMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.deleteSource(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-sources', businessId] });
    },
  });

  return {
    faqs: faqsQuery.data ?? [],
    isLoading: faqsQuery.isLoading,
    createFAQ: createFAQMutation.mutateAsync,
    updateFAQ: (id: string, faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>>) =>
      updateFAQMutation.mutateAsync({ id, faq }),
    deleteFAQ: deleteFAQMutation.mutateAsync,

    // Sources
    sources: sourcesQuery.data ?? [],
    isLoadingSources: sourcesQuery.isLoading,
    syncWebsite: syncWebsiteMutation.mutateAsync,
    isSyncingWebsite: syncWebsiteMutation.isPending,
    resyncSource: resyncSourceMutation.mutateAsync,
    deleteSource: deleteSourceMutation.mutateAsync,
  };
}
