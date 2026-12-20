import { useQuery } from '@tanstack/react-query';
import { useWorkspaceStore } from '../../store/workspace.store';
import { paygNotificationsApi, paygNotificationsKey, type PaygNotice } from './api/paygNotificationsApi';

/**
 * The restaurant's billing notices as Laravel returns them (newest first), split into the one that describes the present and the
 * earlier ones. Owners and managers only; the list is empty when notifications are off. Wallet & Billing and the Overview share this
 * query key, so showing the notice in both places costs one request.
 */
export function useBillingNotices() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser.role) || '').toLowerCase();
  const allowed = role === 'owner' || role === 'manager';
  const query = useQuery({ queryKey: paygNotificationsKey(workspaceId), queryFn: paygNotificationsApi.list, enabled: Boolean(workspaceId) && allowed, staleTime: 60_000 });
  const all: PaygNotice[] = allowed && query.isSuccess ? query.data : [];
  const current = all.find((n) => n.applies) ?? null;
  const earlier = all.filter((n) => n !== current);
  return { allowed, query, current, earlier };
}
