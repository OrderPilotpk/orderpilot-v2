import { useId } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Card } from '../../../components/ui/card';
import { subscriptionBillingApi, type NoticeLanguage } from './subscriptionBillingApi';

const LABELS: Record<NoticeLanguage, string> = { en: 'English', ur: 'اردو (Urdu)' };

/** The language of the subscription e-mails (invoices, reminders, payment and expiry notices). The owner chooses; a manager only sees it. */
export function NoticeLanguageSetting({ workspaceId, isOwner }: { workspaceId: string; isOwner: boolean }) {
  const id = useId();
  const queryClient = useQueryClient();
  const key = ['subscription-notice-language', workspaceId];
  const setting = useQuery({ queryKey: key, queryFn: subscriptionBillingApi.getNoticeLanguage, enabled: Boolean(workspaceId) });
  const change = useMutation({
    mutationFn: subscriptionBillingApi.setNoticeLanguage,
    onSuccess: (data) => queryClient.setQueryData(key, data),
  });

  if (!setting.data) return null;
  return (
    <Card className="p-5 sm:p-6" data-testid="notice-language">
      <label htmlFor={id} className="block text-sm font-medium text-ink">Language of subscription e-mails</label>
      <select
        id={id}
        value={setting.data.language}
        disabled={!isOwner || change.isPending}
        onChange={(e) => change.mutate(e.target.value as NoticeLanguage)}
        className="mt-2 w-full max-w-xs rounded-lg border border-line bg-paper px-3 py-2 text-sm text-ink"
      >
        {setting.data.available.map((code) => <option key={code} value={code}>{LABELS[code]}</option>)}
      </select>
      {!isOwner && <p className="mt-2 text-xs text-ink-muted">Only the restaurant owner can change this.</p>}
      {change.isError && <p role="alert" className="mt-2 text-xs text-danger">The language could not be saved. Try again.</p>}
    </Card>
  );
}
