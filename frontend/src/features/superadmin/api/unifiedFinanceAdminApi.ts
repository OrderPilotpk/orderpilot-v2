import { apiClient } from '../../../api/http';

export interface UnifiedFinanceOverviewFilters {
  period_start?: string | null;
  period_end?: string | null;
  model?: 'all' | 'ppo' | 'monthly';
  business_id?: string;
  currency?: string;
}

export interface MetricWithBreakdown {
  minor: number;
  formatted?: string;
  date_basis?: string;
  accounting_type?: string;
  breakdown: {
    ppo_minor: number;
    ppo_formatted?: string;
    monthly_minor: number;
    monthly_formatted?: string;
    monthly_invoices_count?: number;
  };
}

export interface ReceivablesMetricWithBreakdown extends MetricWithBreakdown {
  count: number;
  items_count?: number;
}

export interface NonPkrReceivable {
  currency: string;
  source: 'ppo' | 'monthly' | 'all';
  billed_minor?: number;
  billed_formatted?: string;
  collected_minor?: number;
  collected_formatted?: string;
  outstanding_minor: number;
  outstanding_formatted?: string;
  overdue_minor: number;
  overdue_formatted?: string;
  invoice_count?: number;
  accounting_notes?: string;
}

export interface UnifiedFinanceOverviewData {
  period: {
    start: string | null;
    end: string | null;
    semantics?: string;
  };
  currency: string;
  finalized_billed: MetricWithBreakdown;
  verified_collected: MetricWithBreakdown;
  outstanding: ReceivablesMetricWithBreakdown;
  overdue: ReceivablesMetricWithBreakdown;
  ppo_accrued_fees: {
    minor: number;
    formatted?: string;
    eligible_order_value_minor: number;
    unfinalized_order_count: number;
    note?: string;
  };
  monthly_active_paid: {
    count: number;
    active_paid_subscriptions?: number;
    effective_monthly_businesses?: number;
    note?: string;
  };
  monthly_run_rate: {
    minor: number;
    formatted?: string;
    note?: string;
  };
  attention_queue: {
    total: number;
    pending_payments_count: number;
    overdue_invoices_count: number;
    overdue_statements_count: number;
  };
  non_pkr_receivables: NonPkrReceivable[];
  by_currency?: Record<string, unknown>;
}

export interface UnifiedPaymentItem {
  id: string;
  billing_model: 'ppo' | 'monthly';
  business_id: string;
  business_name: string;
  amount_minor: number;
  currency: string;
  payment_method: string;
  status: 'pending_verification' | 'verified' | 'rejected' | 'reversed';
  submitted_at: string | null;
  verified_at: string | null;
  reference: string | null;
  has_proof: boolean;
  proof_file_path: string | null;
  document_reference: string | null;
  allocated_minor: number;
  reversal_reason: string | null;
}

export interface UnifiedPaymentsPage {
  data: UnifiedPaymentItem[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface UnifiedPaymentsFilters {
  page?: number;
  per_page?: number;
  model?: 'all' | 'ppo' | 'monthly';
  status?: string;
  search?: string;
  date_from?: string;
  date_to?: string;
  business_id?: string;
  currency?: string;
}

function toQueryString(params: Record<string, unknown>): string {
  const searchParams = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') {
      searchParams.append(key, String(value));
    }
  }
  const str = searchParams.toString();
  return str ? `?${str}` : '';
}

export const unifiedFinanceAdminApi = {
  overview: async (filters: UnifiedFinanceOverviewFilters = {}): Promise<UnifiedFinanceOverviewData> => {
    const res = await apiClient<{ data: UnifiedFinanceOverviewData }>(
      `/superadmin/finance/overview${toQueryString(filters as Record<string, unknown>)}`
    );
    return res.data;
  },

  payments: async (filters: UnifiedPaymentsFilters = {}): Promise<UnifiedPaymentsPage> => {
    return apiClient<UnifiedPaymentsPage>(
      `/superadmin/finance/payments${toQueryString(filters as Record<string, unknown>)}`
    );
  },
};
