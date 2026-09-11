import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { knowledgeApi } from '../api/knowledge.api';
import { FAQItem } from '../types';

export function useKnowledge() {
  const queryClient = useQueryClient();

  const faqsQuery = useQuery({
    queryKey: ['knowledge-faqs'],
    queryFn: knowledgeApi.getFAQs,
  });

  const filesQuery = useQuery({
    queryKey: ['knowledge-files'],
    queryFn: knowledgeApi.getFiles,
  });

  const createFAQMutation = useMutation({
    mutationFn: (faq: Omit<FAQItem, 'id' | 'aiUsageCount'>) => knowledgeApi.createFAQ(faq),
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

  const uploadFileMutation = useMutation({
    mutationFn: (file: { filename: string; fileSize: number; fileType: string }) =>
      knowledgeApi.uploadFile(file),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-files'] });
    },
  });

  const deleteFileMutation = useMutation({
    mutationFn: (id: string) => knowledgeApi.deleteFile(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['knowledge-files'] });
    },
  });

  return {
    faqs: faqsQuery.data ?? [],
    files: filesQuery.data ?? [],
    isLoading: faqsQuery.isLoading || filesQuery.isLoading,
    createFAQ: createFAQMutation.mutateAsync,
    deleteFAQ: deleteFAQMutation.mutateAsync,
    uploadFile: uploadFileMutation.mutateAsync,
    deleteFile: deleteFileMutation.mutateAsync,
  };
}
