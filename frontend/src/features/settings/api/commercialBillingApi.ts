import { apiClient } from '../../../api/http';

export interface CommercialMoney {
  minor: number;
  formatted: string;
  currency: string;
}

export interface CommercialOverview {
  period: { start: string; end: string; label: string };
  orders_handled: number;
  eligible_order_value: CommercialMoney;
  current_fee_rate: { configured: boolean; basis_points: number | null; percent: string | null; effective_from: string | null };
  estimated_charges: CommercialMoney;
  pricing_explanation: string;
}

export interface CommercialOrderRow {
  id: string;
  order_number: string;
  date: string | null;
  source: string;
  source_label: string;
  eligible_value: CommercialMoney;
  applied_rate: { basis_points: number; percent: string } | null;
  fee: CommercialMoney;
  billing_status: 'pending' | 'charged' | 'excluded';
  exclusion_reason: string | null;
  order?: {
    customer_name: string | null;
    completed_at: string | null;
    status: string | null;
    source: string | null;
    table_number: string | null;
    items: Array<{ name: string; quantity: number; variant: string | null; add_ons: unknown; deal: unknown; line_total: number }>;
    delivery_fee: CommercialMoney;
    total: CommercialMoney;
  };
  calculation?: Record<string, unknown> | null;
}

export interface CommercialStatementRow {
  id: string;
  statement_number: string;
  period: { start: string; end: string };
  billable_orders: number;
  included_order_count: number;
  eligible_order_value: CommercialMoney;
  gross_fee: CommercialMoney;
  adjustments: CommercialMoney;
  final_payable: CommercialMoney;
  settled: CommercialMoney;
  outstanding: CommercialMoney;
  statement_status: string;
  collection_status: string;
  finalized_at: string | null;
  due_at: string | null;
  included_orders?: CommercialOrderRow[];
}

interface Page<T> {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}

interface ApiResponse<T> {
  data: T;
  meta?: Page<T>['meta'];
}

export const commercialBillingApi = {
  getOverview: async (): Promise<CommercialOverview> => (await apiClient<ApiResponse<CommercialOverview>>('/billing/overview')).data,
  getOrders: async (page = 1, filters: { search?: string; source?: string; billing_status?: string } = {}): Promise<Page<CommercialOrderRow>> => {
    const params = new URLSearchParams({ page: String(page), per_page: '12' });
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const response = await apiClient<ApiResponse<CommercialOrderRow[]>>(`/billing/orders?${params}`);
    return { data: response.data, meta: response.meta || { current_page: page, last_page: page, per_page: 12, total: response.data.length } };
  },
  getOrder: async (id: string): Promise<CommercialOrderRow> => (await apiClient<ApiResponse<CommercialOrderRow>>(`/billing/orders/${id}`)).data,
  getStatements: async (page = 1, filters: { status?: string; collection_status?: string } = {}): Promise<Page<CommercialStatementRow>> => {
    const params = new URLSearchParams({ page: String(page), per_page: '12' });
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const response = await apiClient<ApiResponse<CommercialStatementRow[]>>(`/billing/statements?${params}`);
    return { data: response.data, meta: response.meta || { current_page: page, last_page: page, per_page: 12, total: response.data.length } };
  },
  getStatement: async (id: string): Promise<CommercialStatementRow> => (await apiClient<ApiResponse<CommercialStatementRow>>(`/billing/statements/${id}`)).data,
};
