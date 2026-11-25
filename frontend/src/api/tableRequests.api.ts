import { apiClient } from './http';

export type TableServiceRequest = {
  id: string;
  tableSessionId?: string | null;
  type: 'call_waiter' | 'request_bill';
  status: 'requested' | 'acknowledged' | 'resolved';
  reason?: string | null;
  tableNumber: string;
  requestedAt?: string | null;
  acknowledgedAt?: string | null;
  resolvedAt?: string | null;
};

export type TableBlocker = { code: string; orderId?: string; orderNumber?: string };

export type OpenTableSession = {
  id: string;
  tableNumber: string;
  status: 'active' | 'closed';
  openedAt?: string | null;
  lastActivityAt?: string | null;
  orderCount: number;
  tableTotal: number;
  amountPaid: number;
  amountDue: number;
  canSettleAndClose: boolean;
  blockers: TableBlocker[];
  pendingRequests: { callWaiter: boolean; requestBill: boolean };
};

export type TableBill = {
  sessionId: string;
  tableNumber: string;
  status: 'active' | 'closed';
  tableTotal: number;
  amountPaid: number;
  amountDue: number;
  canSettleAndClose: boolean;
  blockers: Array<{ code: string; orderId?: string; orderNumber?: string }>;
  orders: Array<{ id: string; orderNumber: string; status: string; total: number; paymentStatus: string; kitchenHandedOffAt?: string | null }>;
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

export const tableBillsApi = {
  listOpen: async (): Promise<OpenTableSession[]> =>
    (await apiClient<ApiResponse<{ sessions: OpenTableSession[] }>>('/restaurant/table-sessions')).data?.sessions ?? [],
  get: async (sessionId: string): Promise<TableBill> =>
    (await apiClient<ApiResponse<TableBill>>(`/restaurant/table-sessions/${sessionId}/bill`)).data,
  settleAndClose: async (sessionId: string): Promise<TableBill> =>
    (await apiClient<ApiResponse<TableBill>>(`/restaurant/table-sessions/${sessionId}/settle-and-close`, { method: 'POST' })).data,
};
