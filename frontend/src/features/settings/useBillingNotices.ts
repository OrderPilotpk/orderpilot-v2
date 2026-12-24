import { useQuery } from '@tanstack/react-query';
import { useWorkspaceStore } from '../../store/workspace.store';
import { paygNotificationsApi, paygNotificationsKey, type PaygNotice } from './api/paygNotificationsApi';

/**
 * The restaurant's billing notices as Laravel returns them (newest first), split into the ones that still describe the present (active)
 * and the stale ones (earlier). Owners and managers only; the list is empty when notifications are off. Wallet & Billing and the Overview share this
 * query key, so showing the notice in both places costs one request.
 */
export function useBillingNotices() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser.role) || '').toLowerCase();
  const allowed = role === 'owner' || role === 'manager';
  const query = useQuery({ queryKey: paygNotificationsKey(workspaceId), queryFn: paygNotificationsApi.list, enabled: Boolean(workspaceId) && allowed, staleTime: 60_000 });
  const all: PaygNotice[] = allowed && query.isSuccess ? query.data : [];
  // Every notice that still describes the present stays open (an unfixed problem must not be hidden); only stale ones are "earlier".
  const active = all.filter((n) => n.applies);
  const earlier = all.filter((n) => !n.applies);
  return { allowed, query, active, current: active[0] ?? null, earlier };
}
