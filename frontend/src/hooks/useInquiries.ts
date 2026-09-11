import { useWorkspaceStore } from '../store/workspace.store';
import { useAgency } from './useAgency';
import { useOther } from './useOther';
import { Inquiry, InquiryStatus } from '../types';

export function useInquiries() {
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const agencyHook = useAgency();
  const otherHook = useOther();

  if (vertical === 'other') {
    return {
      vertical: 'other' as const,
      inquiries: otherHook.inquiries as Inquiry[],
      isLoading: otherHook.isLoading,
      isError: otherHook.isError,
      updateInquiryStatus: (id: string, status: InquiryStatus) =>
        otherHook.updateInquiryStatus(id, status),
      updateInquiryNotes: (id: string, notes: string) =>
        otherHook.updateInquiryNotes(id, notes),
      createInquiry: (
        data: Omit<Inquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
      ) => otherHook.createInquiry(data),
      analytics: otherHook.analytics,
    };
  }

  return {
    vertical: 'agency' as const,
    inquiries: agencyHook.inquiries as Inquiry[],
    isLoading: agencyHook.isLoading,
    isError: agencyHook.isError,
    updateInquiryStatus: (id: string, status: InquiryStatus) =>
      agencyHook.updateInquiryStatus(id, status),
    updateInquiryNotes: (id: string, notes: string) =>
      agencyHook.updateInquiryNotes(id, notes),
    createInquiry: (
      data: Omit<Inquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
    ) => agencyHook.createInquiry(data),
    analytics: agencyHook.analytics,
  };
}
