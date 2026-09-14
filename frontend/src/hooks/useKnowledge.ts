import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { knowledgeApi } from '../api/knowledge.api';
import { FAQItem } from '../types';

export function useKnowledge() {
  const queryClient = useQueryClient();

  const faqsQuery = useQuery({
    queryKey: ['knowledge-faqs'],
    queryFn: knowledgeApi.getFAQs,
  });

  const createFAQMutation = useMutation({
    mutationFn: (faq: Omit<FAQItem, 'id' | 'aiUsageCount'>) => knowledgeApi.createFAQ(faq),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs'] });
    },
  });

  const updateFAQMutation = useMutation({
    mutationFn: ({ id, faq }: { id: string; faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>> }) =>
      knowledgeApi.updateFAQ(id, faq),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs'] });
    },
  });

  const deleteFAQMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.deleteFAQ(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-faqs'] });
    },
  });

  return {
    faqs: faqsQuery.data ?? [],
    isLoading: faqsQuery.isLoading,
    createFAQ: createFAQMutation.mutateAsync,
    updateFAQ: (id: string, faq: Partial<Omit<FAQItem, 'id' | 'aiUsageCount'>>) =>
      updateFAQMutation.mutateAsync({ id, faq }),
    deleteFAQ: deleteFAQMutation.mutateAsync,
  };
}
