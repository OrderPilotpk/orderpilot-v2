import { apiClient } from '../../../api/http';

export type ProviderMode = 'managed' | 'business_api';
export type BillingType = 'prepaid' | 'postpaid';

export interface ApiResponse<T> {
  data: T;
  meta?: PaginationMeta;
  message?: string;
}

export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface Money {
  amount: string;
  currency: string;
  display_minor: number;
}

export interface AiModel {
  id: string;
  provider: string;
  provider_model_id: string;
  display_name: string;
  tier: string | null;
  status: string;
  approval_status?: string | null;
  is_preview?: boolean;
  is_internal?: boolean;
  fallback_only?: boolean;
  runtime_compatible?: boolean;
  business_selectable?: boolean;
  discovered_at?: string | null;
  enabled_for_businesses: boolean;
  is_default: boolean;
  pricing_versions: PricingVersion[] | null;
}

export interface PricingVersion {
  id: string;
  version: string;
  currency: string;
  effective_from: string;
  effective_until: string | null;
  status: string;
  pricing_data: Record<string, string | number | null>;
  source_url: string | null;
  notes: string | null;
}

export interface CredentialState {
  configured: boolean;
  last_four: string | null;
  status: string | null;
  verified_at: string | null;
  configured_by: string | null;
}

export interface ProviderConfiguration {
  provider: string;
  provider_mode: ProviderMode;
  runtime_state: string;
  selected_model: AiModel | null;
  connection_status: string;
  credential: CredentialState;
}

export interface BusinessSummary {
  id: string;
  name: string;
  type: string;
  currency: string;
  timezone: string;
}

export interface BillingAccountingSnapshot {
  billing_type: BillingType;
  currency: string;
  allocated_budget: string;
  consumed: string;
  remaining_balance: string;
  spend_limit: string | null;
  current_accrued_charges: string;
  remaining_spend_limit: string | null;
  hard_stop_enabled: boolean;
  alert_thresholds: number[] | null;
}

export interface BillingSnapshot {
  billing_type: BillingType;
  currency: string;
  accounting: BillingAccountingSnapshot;
  used_percent: string | null;
  allocated_budget: Money | null;
  consumed: Money | null;
  remaining_balance: Money | null;
  current_accrued_charges: Money | null;
  spend_limit: Money | null;
  remaining_spend_limit: Money | null;
  hard_stop_enabled: boolean;
  alert_thresholds: number[] | null;
}

export interface AiProviderCall {
  id: string;
  timestamp: string | null;
  status: string;
  provider_mode: ProviderMode | string;
  requested_model: string | null;
  actual_model: string | null;
  call_type: string;
  token_summary: {
    input: number | null;
    output: number | null;
    thinking: number | null;
    cached_input: number | null;
    audio_input: number | null;
  };
  provider_cost_usd: Money | null;
  provider_cost_pkr: Money | null;
  managed_service_fee_pkr: Money | null;
  billable_ai_total_pkr: Money | null;
  financial_status: string | null;
}

export interface BillingStatement {
  id: string;
  statement_number: string;
  period: {
    start: string | null;
    end: string | null;
    semantics: string;
  };
  billing_type: BillingType;
  statement_type: string;
  statement_status: string;
  collection_status: string;
  provider_cost_pkr: Money | null;
  managed_service_fee_pkr: Money | null;
  billable_ai_total_pkr: Money | null;
  final_payable: Money;
  settled_amount: Money;
  outstanding_amount: Money;
  usage_summary: Record<string, string | number | boolean | null>;
  finalized_at: string | null;
  business?: { id: string; name: string; type?: string };
  collections?: Array<{ id: string; status: string; amount?: Money | null; collected_at?: string | null }>;
}

export interface OwnerAiUsage {
  business: BusinessSummary;
  ai: {
    enabled: boolean;
    provider: ProviderConfiguration;
  };
  billing: BillingSnapshot;
  recent_provider_calls: {
    data: AiProviderCall[];
    meta: PaginationMeta;
  };
  recent_statements: {
    data: BillingStatement[];
    meta: PaginationMeta;
  };
}

export interface ProviderConfigurationInput {
  provider_mode: ProviderMode;
  selected_model_id: string | null;
}

export interface CredentialWriteResponse {
  configured: boolean;
  last_four?: string | null;
  status?: string | null;
  verified_at?: string | null;
  configured_by?: string | null;
}

export const aiUsageApi = {
  getOwnerUsage: async (): Promise<OwnerAiUsage> => {
    const response = await apiClient<ApiResponse<OwnerAiUsage>>('/ai/usage');
    return response.data;
  },

  getApprovedModels: async (): Promise<AiModel[]> => {
    const response = await apiClient<ApiResponse<AiModel[]>>('/ai/models');
    return response.data;
  },

  updateProviderConfiguration: async (payload: ProviderConfigurationInput): Promise<ProviderConfiguration> => {
    const response = await apiClient<ApiResponse<ProviderConfiguration>>('/ai/provider', {
      method: 'PATCH',
      body: JSON.stringify(payload),
    });
    return response.data;
  },

  saveBusinessCredential: async (apiKey: string): Promise<CredentialWriteResponse> => {
    const response = await apiClient<ApiResponse<CredentialWriteResponse>>('/ai/credential', {
      method: 'PUT',
      body: JSON.stringify({ api_key: apiKey }),
    });
    return response.data;
  },

  removeBusinessCredential: async (): Promise<CredentialWriteResponse> => {
    const response = await apiClient<ApiResponse<CredentialWriteResponse>>('/ai/credential', {
      method: 'DELETE',
    });
    return response.data;
  },

  getProviderCalls: async (page = 1, perPage = 20): Promise<ApiResponse<AiProviderCall[]>> => {
    return apiClient<ApiResponse<AiProviderCall[]>>('/ai/provider-calls?page=' + page + '&per_page=' + perPage);
  },

  getStatements: async (page = 1, perPage = 20): Promise<ApiResponse<BillingStatement[]>> => {
    return apiClient<ApiResponse<BillingStatement[]>>('/ai/statements?page=' + page + '&per_page=' + perPage);
  },

  getStatementDetail: async (statementId: string): Promise<BillingStatement> => {
    const response = await apiClient<ApiResponse<BillingStatement>>('/ai/statements/' + statementId);
    return response.data;
  },
};

export function formatMoney(money: Money | null | undefined, fallback = '—'): string {
  if (!money) return fallback;
  return formatDecimal(money.amount) + ' ' + money.currency;
}

export function formatDecimal(value: string): string {
  const trimmed = value.trim();
  if (!/^-?(?:\d+|\d*\.\d+)$/.test(trimmed)) return '—';

  const negative = trimmed.startsWith('-');
  const unsigned = negative ? trimmed.slice(1) : trimmed;
  const [integerPart, rawFraction = ''] = unsigned.split('.');
  const fraction = rawFraction.padEnd(3, '0');
  const roundedMinor = BigInt(integerPart || '0') * 100n
    + BigInt(fraction.slice(0, 2))
    + (Number(fraction[2]) >= 5 ? 1n : 0n);
  const major = roundedMinor / 100n;
  const minor = String(roundedMinor % 100n).padStart(2, '0');
  const grouped = major.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');

  return (negative ? '-' : '') + grouped + '.' + minor;
}

export function formatTokens(value: number | null | undefined): string {
  return value === null || value === undefined ? '—' : value.toLocaleString();
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? '—'
    : date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

export function formatPeriod(start: string | null, end: string | null): string {
  if (!start || !end) return '—';
  const startDate = new Date(start);
  const endDate = new Date(end);
  if (Number.isNaN(startDate.getTime()) || Number.isNaN(endDate.getTime())) return '—';
  return startDate.toLocaleDateString() + ' – ' + endDate.toLocaleDateString();
}
