import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../../api/http';
import type { BillingModelHistory, Readiness, ScheduleBody, SwitchBody, TargetModel, TransitionRow } from './transitionTypes';

const BASE = '/superadmin/billing-model';
const post = (payload?: unknown): RequestInit => ({ method: 'POST', body: JSON.stringify(payload ?? {}) });
const id = encodeURIComponent;

/** SuperAdmin billing-model client. Success envelope is `{ data, meta? }`. */
export const transitionApi = {
  history: async (businessId: string) => (await apiClient<{ data: BillingModelHistory }>(`${BASE}/businesses/${id(businessId)}/history`)).data,
  readiness: async (businessId: string, to: TargetModel, opts: { when?: string; transitionId?: string; planVersionId?: string } = {}) => {
    const q = new URLSearchParams({ to });
    if (opts.when) q.set('when', opts.when);
    if (opts.transitionId) q.set('transition_id', opts.transitionId);
    if (opts.planVersionId) q.set('plan_version_id', opts.planVersionId);
    return (await apiClient<{ data: Readiness }>(`${BASE}/businesses/${id(businessId)}/readiness?${q.toString()}`)).data;
  },
  switchNow: async (businessId: string, body: SwitchBody) => (await apiClient<{ data: TransitionRow }>(`${BASE}/businesses/${id(businessId)}/switch`, post(body))).data,
  schedule: async (businessId: string, body: ScheduleBody) => (await apiClient<{ data: TransitionRow }>(`${BASE}/businesses/${id(businessId)}/transitions`, post(body))).data,
  cancel: async (transitionId: string, body: { reason: string; lock_version?: number }) => (await apiClient<{ data: TransitionRow }>(`${BASE}/transitions/${id(transitionId)}/cancel`, post(body))).data,
  reschedule: async (transitionId: string, body: { reason: string; idempotency_key: string; lock_version?: number }) => (await apiClient<{ data: TransitionRow }>(`${BASE}/transitions/${id(transitionId)}/reschedule`, post(body))).data,
  retry: async (transitionId: string, body: { reason?: string; lock_version?: number }) => (await apiClient<{ data: TransitionRow }>(`${BASE}/transitions/${id(transitionId)}/retry`, post(body))).data,
};

export const MODEL_KEYS = { history: ['billing-model-history'], readiness: ['billing-model-readiness'] } as const;

export const useBillingHistory = (businessId: string) => useQuery({ queryKey: [...MODEL_KEYS.history, businessId], queryFn: () => transitionApi.history(businessId), refetchOnWindowFocus: false });
export const useReadiness = (businessId: string, to: TargetModel | null, opts: { when?: string | null; transitionId?: string } = {}) => useQuery({
  queryKey: [...MODEL_KEYS.readiness, businessId, to, opts.when ?? 'now', opts.transitionId ?? ''],
  queryFn: () => transitionApi.readiness(businessId, to!, { when: opts.when ?? undefined, transitionId: opts.transitionId }),
  enabled: to !== null, refetchOnWindowFocus: false,
});

/** Every mutation refreshes the history, the readiness, the invoices and the open business, so no stale model state stays on screen. */
export function useTransitionMutations(businessId: string) {
  const client = useQueryClient();
  const opts = {
    onSettled: () => {
      for (const key of [MODEL_KEYS.history, MODEL_KEYS.readiness, ['sub-invoices'], ['superadmin-business-detail']]) void client.invalidateQueries({ queryKey: key });
    },
  };
  return {
    switchNow: useMutation({ mutationFn: (body: SwitchBody) => transitionApi.switchNow(businessId, body), ...opts }),
    schedule: useMutation({ mutationFn: (body: ScheduleBody) => transitionApi.schedule(businessId, body), ...opts }),
    cancel: useMutation({ mutationFn: (v: { id: string; reason: string; lock_version?: number }) => transitionApi.cancel(v.id, { reason: v.reason, lock_version: v.lock_version }), ...opts }),
    reschedule: useMutation({ mutationFn: (v: { id: string; reason: string; idempotency_key: string; lock_version?: number }) => transitionApi.reschedule(v.id, { reason: v.reason, idempotency_key: v.idempotency_key, lock_version: v.lock_version }), ...opts }),
    retry: useMutation({ mutationFn: (v: { id: string; reason?: string; lock_version?: number }) => transitionApi.retry(v.id, { reason: v.reason, lock_version: v.lock_version }), ...opts }),
  };
}
