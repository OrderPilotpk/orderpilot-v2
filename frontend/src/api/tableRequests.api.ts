import { apiClient } from './http';

export type TableServiceRequest = { id: string; type: 'call_waiter' | 'request_bill'; status: 'requested' | 'acknowledged'; reason?: string | null; tableNumber: string; requestedAt?: string | null; acknowledgedAt?: string | null; resolvedAt?: string | null };
type ApiResponse<T> = { data: T };

export const tableRequestsApi = {
  list: async (): Promise<TableServiceRequest[]> => (await apiClient<ApiResponse<TableServiceRequest[]>>('/restaurant/table-requests')).data ?? [],
  acknowledge: async (id: string): Promise<TableServiceRequest> => (await apiClient<ApiResponse<TableServiceRequest>>(`/restaurant/table-requests/${id}/acknowledge`, { method: 'POST' })).data,
  resolve: async (id: string): Promise<TableServiceRequest> => (await apiClient<ApiResponse<TableServiceRequest>>(`/restaurant/table-requests/${id}/resolve`, { method: 'POST' })).data,
};
