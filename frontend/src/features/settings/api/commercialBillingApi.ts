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

export interface CommercialReminderMoney {
  amount_minor: number | null;
  currency: string;
}

export interface CommercialReminderCurrencyState {
  currency: string;
  state: 'clear' | 'action_required' | 'payment_partially_submitted' | 'payment_awaiting_verification' | string;
  outstanding: CommercialReminderMoney;
  pending_verification: CommercialReminderMoney;
}

export interface CommercialReminderEvent {
  id: string;
  statement_id: string;
  statement_number: string | null;
  event_type: string;
  title: string;
  message: string;
  currency: string;
  amount_due: CommercialReminderMoney;
  amount_due_minor: number;
  due_at: string | null;
  payment_coverage_state: string;
  pending_payment: CommercialReminderMoney;
  pending_payment_minor: number;
  created_at: string | null;
}

export interface CommercialReminderState {
  state: 'clear' | 'action_required' | 'payment_partially_submitted' | 'payment_awaiting_verification' | string;
  outstanding: CommercialReminderMoney;
  pending_verification: CommercialReminderMoney;
  latest_event: CommercialReminderEvent | null;
  events: CommercialReminderEvent[];
  currencies: CommercialReminderCurrencyState[];
}

export interface StatementPaymentAllocation {
  id: string;
  payment_id: string;
  amount: CommercialMoney;
  payment_status: string | null;
  payment_method: string | null;
  external_reference: string | null;
  verified_at: string | null;
  created_at: string | null;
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
  currency?: string;
  receiving_accounts_snapshot?: CommercialReceivingAccountSnapshot[] | null;
  pdf?: {
    status: 'queued' | 'generating' | 'ready' | 'failed';
    generated_at: string | null;
    available: boolean;
  } | null;
  included_orders?: CommercialOrderRow[];
  payment_allocations?: StatementPaymentAllocation[];
}

export type CommercialPaymentStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';
export type CommercialPaymentMethod = 'bank_transfer' | 'easypaisa' | 'jazzcash' | 'raast' | 'cash' | 'other';

export interface CommercialPaymentAllocation {
  id: string;
  statement_id: string;
  statement_number: string | null;
  amount: CommercialMoney;
  created_at: string | null;
}

export interface CommercialPaymentProofMeta {
  id: string;
  mime_type: string;
  file_size_bytes: number;
  uploaded_at: string | null;
  original_name: string;
}

export interface CommercialPayment {
  id: string;
  amount: CommercialMoney;
  currency: string;
  payment_method: CommercialPaymentMethod;
  external_reference: string | null;
  status: CommercialPaymentStatus;
  submitted_at: string | null;
  verified_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  reversed_at: string | null;
  reversal_reason: string | null;
  notes: string | null;
  has_proof: boolean;
  proof?: CommercialPaymentProofMeta | null;
  allocations: CommercialPaymentAllocation[];
}

export interface SubmitPaymentPayload {
  amount_minor: number;
  currency: string;
  payment_method: CommercialPaymentMethod;
  external_reference?: string | null;
  notes?: string | null;
  idempotency_key?: string | null;
}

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
  getStatements: async (page = 1, filters: { status?: string; collection_status?: string } = {}): Promise<Page<CommercialStatementRow>> => {
    const params = new URLSearchParams({ page: String(page), per_page: '12' });
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const response = await apiClient<ApiResponse<CommercialStatementRow[]>>(`/billing/statements?${params}`);
    return { data: response.data, meta: response.meta || { current_page: page, last_page: page, per_page: 12, total: response.data.length } };
  },
  getStatement: async (id: string): Promise<CommercialStatementRow> => (await apiClient<ApiResponse<CommercialStatementRow>>(`/billing/statements/${id}`)).data,
  getStatementPdfBlob: async (statementId: string): Promise<Blob> => apiBlob(`/billing/statements/${statementId}/pdf`),
  getPayments: async (page = 1, filters: { status?: string; payment_method?: string } = {}): Promise<Page<CommercialPayment>> => {
    const params = new URLSearchParams({ page: String(page), per_page: '12' });
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const response = await apiClient<ApiResponse<CommercialPayment[]>>(`/billing/payments?${params}`);
    return { data: response.data, meta: response.meta || { current_page: page, last_page: page, per_page: 12, total: response.data.length } };
  },
  getPayment: async (id: string): Promise<CommercialPayment> => (await apiClient<ApiResponse<CommercialPayment>>(`/billing/payments/${id}`)).data,
  submitPayment: async (payload: SubmitPaymentPayload): Promise<CommercialPayment> => {
    const response = await apiClient<ApiResponse<CommercialPayment>>('/billing/payments', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    return response.data;
  },
  uploadPaymentProof: async (paymentId: string, file: File): Promise<CommercialPaymentProofMeta> => {
    const formData = new FormData();
    formData.append('file', file);
    const response = await apiClient<ApiResponse<CommercialPaymentProofMeta>>(`/billing/payments/${paymentId}/proof`, {
      method: 'POST',
      body: formData,
    });
    return response.data;
  },
  getPaymentProofBlob: async (paymentId: string): Promise<Blob> => {
    return apiBlob(`/billing/payments/${paymentId}/proof`);
  },
  getReceivingAccounts: async (): Promise<CommercialReceivingAccount[]> => {
    return (await apiClient<ApiResponse<CommercialReceivingAccount[]>>('/billing/receiving-accounts')).data;
  },
  getReminders: async (): Promise<CommercialReminderState> => {
    return (await apiClient<ApiResponse<CommercialReminderState>>('/billing/reminders')).data;
  },
};
