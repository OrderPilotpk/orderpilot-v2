import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { knowledgeApi } from '../api/knowledge.api';
import { FAQItem } from '../types';
import { useWorkspaceStore } from '../store/workspace.store';
import { KnowledgeSourceItem } from '../types';

export function shouldPollKnowledgeSources(sources: KnowledgeSourceItem[] | undefined): boolean {
  return sources?.some((source) => ['pending', 'processing'].includes(source.indexing_status || '')) ?? false;
}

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
    refetchInterval: (query) => {
      const sources = query.state.data;
      return shouldPollKnowledgeSources(sources) ? 4000 : false;
    },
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
    faqsError: faqsQuery.error,
    isLoadingFaqs: faqsQuery.isLoading,
    isLoading: faqsQuery.isLoading,
    createFAQ: createFAQMutation.mutateAsync,
    updateFAQ: (id: string, faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>>) =>
      updateFAQMutation.mutateAsync({ id, faq }),
    deleteFAQ: deleteFAQMutation.mutateAsync,

    // Sources
    sources: sourcesQuery.data ?? [],
    sourcesError: sourcesQuery.error,
    isLoadingSources: sourcesQuery.isLoading,
    syncWebsite: syncWebsiteMutation.mutateAsync,
    isSyncingWebsite: syncWebsiteMutation.isPending,
    resyncSource: resyncSourceMutation.mutateAsync,
    deleteSource: deleteSourceMutation.mutateAsync,
  };
}
