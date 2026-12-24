import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../../api/http';
import type { CreatePlanPayload, DraftPayload, Plan, PlanCatalog, PlanStatus, PresentationPayload } from './planTypes';

const BASE = '/superadmin/commercial-billing';
const body = (payload: unknown): RequestInit => ({ body: JSON.stringify(payload) });
const planPath = (id: string) => `${BASE}/subscription-plans/${encodeURIComponent(id)}`;

/** Plan Builder API client (docs/billing/PLAN_BUILDER_API.md). Success envelope is `{ data }`. */
export const planApi = {
  catalog: async (): Promise<PlanCatalog> => (await apiClient<{ data: PlanCatalog }>(`${BASE}/plan-catalog`)).data,
  list: async (status?: PlanStatus): Promise<Plan[]> => (await apiClient<{ data: Plan[] }>(`${BASE}/subscription-plans${status ? `?status=${status}` : ''}`)).data,
  get: async (id: string): Promise<Plan> => (await apiClient<{ data: Plan }>(planPath(id))).data,
  create: async (payload: CreatePlanPayload): Promise<Plan> => (await apiClient<{ data: Plan }>(`${BASE}/subscription-plans`, { method: 'POST', ...body(payload) })).data,
  saveDraft: async (id: string, payload: DraftPayload & { change_reason: string }): Promise<Plan> =>
    (await apiClient<{ data: Plan }>(`${planPath(id)}/draft`, { method: 'PUT', ...body(payload) })).data,
  present: async (id: string, payload: PresentationPayload): Promise<Plan> =>
    (await apiClient<{ data: Plan }>(planPath(id), { method: 'PATCH', ...body(payload) })).data,
  publish: async (id: string, versionId: string, reason: string): Promise<Plan> =>
    (await apiClient<{ data: Plan }>(`${planPath(id)}/publish`, { method: 'POST', ...body({ version_id: versionId, reason }) })).data,
  archive: async (id: string, reason: string): Promise<Plan> => (await apiClient<{ data: Plan }>(`${planPath(id)}/archive`, { method: 'POST', ...body({ reason }) })).data,
  restore: async (id: string, reason: string): Promise<Plan> => (await apiClient<{ data: Plan }>(`${planPath(id)}/restore`, { method: 'POST', ...body({ reason }) })).data,
  remove: async (id: string): Promise<void> => {
    try {
      await apiClient<unknown>(planPath(id), { method: 'DELETE' });
    } catch (error) {
      // The contract does not state the DELETE body; an empty 2xx body is a success (apiClient parses JSON unconditionally).
      if (error instanceof SyntaxError) return;
      throw error;
    }
  },
};

export const PLAN_KEYS = { catalog: ['plan-catalog'], list: ['subscription-plans'], one: ['subscription-plan'] } as const;

export const usePlanCatalog = () => useQuery({ queryKey: PLAN_KEYS.catalog, queryFn: planApi.catalog, staleTime: 5 * 60_000 });
export const usePlans = (status?: PlanStatus) => useQuery({ queryKey: [...PLAN_KEYS.list, status ?? 'all'], queryFn: () => planApi.list(status) });
export const usePlan = (id: string | null) => useQuery({ queryKey: [...PLAN_KEYS.one, id], queryFn: () => planApi.get(id!), enabled: !!id });

/** Every mutation refreshes the list and the open plan so badges, draft-ahead markers and history stay true. */
export function usePlanMutations() {
  const client = useQueryClient();
  const opts = {
    onSettled: () => {
      void client.invalidateQueries({ queryKey: PLAN_KEYS.list });
      void client.invalidateQueries({ queryKey: PLAN_KEYS.one });
    },
  };
  return {
    create: useMutation({ mutationFn: planApi.create, ...opts }),
    saveDraft: useMutation({ mutationFn: ({ id, ...payload }: DraftPayload & { change_reason: string; id: string }) => planApi.saveDraft(id, payload), ...opts }),
    present: useMutation({ mutationFn: ({ id, ...payload }: PresentationPayload & { id: string }) => planApi.present(id, payload), ...opts }),
    publish: useMutation({ mutationFn: ({ id, versionId, reason }: { id: string; versionId: string; reason: string }) => planApi.publish(id, versionId, reason), ...opts }),
    archive: useMutation({ mutationFn: ({ id, reason }: { id: string; reason: string }) => planApi.archive(id, reason), ...opts }),
    restore: useMutation({ mutationFn: ({ id, reason }: { id: string; reason: string }) => planApi.restore(id, reason), ...opts }),
    remove: useMutation({ mutationFn: (id: string) => planApi.remove(id), ...opts }),
  };
}
