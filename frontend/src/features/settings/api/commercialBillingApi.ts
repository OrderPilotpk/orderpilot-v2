import { apiClient, apiBlob } from '../../../api/http';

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
  /** On a free trial nothing is charged, so the screen shows the days left instead of a fee rate. */
  free_trial?: { active: boolean; ends_at: string | null; days_remaining: number | null };
  current_week: {
    period: {
      start: string;
      end: string;
      semantics: string;
    };
    billable_orders: number;
    billable_sales: CommercialMoney;
    gross_fee: CommercialMoney;
    adjustments: CommercialMoney;
    estimated_fee: CommercialMoney;
  };
  receivables: {
    amount_due: CommercialMoney;
    overdue: CommercialMoney;
    outstanding_bill_count: number;
    overdue_bill_count: number;
    next_due_at: string | null;
  };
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

export interface CommercialReceivingAccount {
  id: string;
  method: 'bank_transfer' | 'raast' | 'easypaisa' | 'jazzcash' | string;
  label: string;
  provider_name: string | null;
  account_title: string;
  account_number: string | null;
  iban: string | null;
  raast_id: string | null;
  instructions: string | null;
}

export type CommercialReceivingAccountSnapshot = Omit<CommercialReceivingAccount, 'id'>;


export interface Page<T> {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}

interface ApiResponse<T> {
  data: T;
  meta?: Page<T>['meta'];
}

/** Converts a positive decimal currency string to an exact integer minor units (rejects <= 0, >2 decimals, exponentials). */
export function decimalToMinor(value: string): number | null {
  const normalized = value.trim();
  if (!/^\d+(?:\.\d{1,2})?$/.test(normalized)) return null;
  const [whole, fraction = ''] = normalized.split('.');
  const minor = `${whole}${fraction.padEnd(2, '0')}`;
  const result = Number(minor);
  if (!Number.isSafeInteger(result) || result <= 0) return null;
  return result;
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
  getReceivingAccounts: async (): Promise<CommercialReceivingAccount[]> => {
    return (await apiClient<ApiResponse<CommercialReceivingAccount[]>>('/billing/receiving-accounts')).data;
  },
};
