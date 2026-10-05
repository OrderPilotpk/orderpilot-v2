import { apiClient } from './http';

export type TableServiceRequest = {
  id: string;
  type: 'call_waiter' | 'request_bill';
  status: 'requested' | 'acknowledged' | 'resolved';
  reason?: string | null;
  tableNumber: string;
  requestedAt?: string | null;
  acknowledgedAt?: string | null;
  resolvedAt?: string | null;
};

export type OrderChangeRequest = {
  id: string;
  orderId: string;
  orderNumber?: string | null;
  tableNumber?: string | null;
  type: 'change_order' | 'cancel_order';
  status: 'requested' | 'acknowledged' | 'rejected' | 'resolved';
  customerNote?: string | null;
  reasonCode?: string | null;
  rejectionReason?: string | null;
  resolutionNote?: string | null;
  orderStatus?: string | null;
  requestedAt?: string | null;
  acknowledgedAt?: string | null;
  rejectedAt?: string | null;
  resolvedAt?: string | null;
};

type ApiResponse<T> = { data: T };

export const tableRequestsApi = {
  list: async (): Promise<TableServiceRequest[]> =>
    (await apiClient<ApiResponse<TableServiceRequest[]>>('/restaurant/table-requests')).data ?? [],
  acknowledge: async (id: string): Promise<TableServiceRequest> =>
    (await apiClient<ApiResponse<TableServiceRequest>>(`/restaurant/table-requests/${id}/acknowledge`, { method: 'POST' })).data,
  resolve: async (id: string): Promise<TableServiceRequest> =>
    (await apiClient<ApiResponse<TableServiceRequest>>(`/restaurant/table-requests/${id}/resolve`, { method: 'POST' })).data,
};

export const orderChangeRequestsApi = {
  list: async (): Promise<OrderChangeRequest[]> =>
    (await apiClient<ApiResponse<OrderChangeRequest[]>>('/restaurant/order-change-requests')).data ?? [],
  acknowledge: async (id: string): Promise<OrderChangeRequest> =>
    (await apiClient<ApiResponse<OrderChangeRequest>>(`/restaurant/order-change-requests/${id}/acknowledge`, { method: 'POST' })).data,
  reject: async (id: string, rejectionReason: string): Promise<OrderChangeRequest> =>
    (await apiClient<ApiResponse<OrderChangeRequest>>(`/restaurant/order-change-requests/${id}/reject`, {
      method: 'POST',
      body: JSON.stringify({ rejection_reason: rejectionReason }),
    })).data,
  resolve: async (id: string, resolutionNote?: string): Promise<OrderChangeRequest> =>
    (await apiClient<ApiResponse<OrderChangeRequest>>(`/restaurant/order-change-requests/${id}/resolve`, {
      method: 'POST',
      body: JSON.stringify(resolutionNote ? { resolution_note: resolutionNote } : {}),
    })).data,
};
