import { apiClient } from '../../../../api/http';
import {
  AiModel,
  AiProviderCall,
  ApiResponse,
  BillingSnapshot,
  BillingStatement,
  CredentialState,
  Money,
  PaginationMeta,
  ProviderConfiguration,
} from '../../../settings/api/aiUsageApi';

export interface AdminAiOverview {
  businesses: { ai_enabled: number; managed: number; business_api_configured: number };
  financial: { provider_cost_pkr: Money | null; managed_service_fee_pkr: Money | null; billable_ai_total_pkr: Money | null };
  financial_unresolved_calls: number;
  provider_health: Record<string, { calls: number; status: string }>;
}

export interface AdminBusinessRow {
  id: string;
  name: string;
  type: string;
  ai_enabled: boolean;
  provider_mode: string | null;
  selected_model: AiModel | null;
  billing_type: 'prepaid' | 'postpaid' | null;
  connection_status: string | null;
  financial_health: string;
}

export interface BusinessAiUsageDetail {
  business: { id: string; name: string; type: string; currency: string; timezone: string };
  ai: { enabled: boolean; provider: ProviderConfiguration };
  billing: BillingSnapshot;
  recent_provider_calls: { data: AiProviderCall[]; meta: PaginationMeta };
  recent_statements: { data: BillingStatement[]; meta: PaginationMeta };
  configuration_audit: { provider_configured_by: string | null; provider_configured_at: string | null; billing_updated_at: string | null };
  global_managed_fee_percent: string | null;
}

export interface FxSnapshot {
  id: string;
  base_currency: string;
  quote_currency: string;
  rate: string;
  effective_from: string | null;
  effective_until: string | null;
  source: string | null;
  created_at: string | null;
}

export interface BillingConfigurationInput {
  billing_type: 'prepaid' | 'postpaid';
  postpaid_spend_limit: string | null;
  hard_stop_enabled: boolean;
  alert_thresholds: number[];
  managed_fee_mode: 'global' | 'custom';
  managed_fee_percent: string | null;
  billing_cycle_anchor?: number | null;
}

export interface StatementFilters {
  business_id?: string;
  billing_type?: string;
  statement_status?: string;
  collection_status?: string;
  page?: number;
  per_page?: number;
}

const query = (params: Record<string, string | number | undefined>) => {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => value !== undefined && search.set(key, String(value)));
  const result = search.toString();
  return result ? `?${result}` : '';
};

export const adminAiApi = {
  getOverview: async () => (await apiClient<ApiResponse<AdminAiOverview>>('/superadmin/ai/overview')).data,
  getBusinesses: async (params: { search?: string; provider_mode?: string; billing_type?: string; ai_enabled?: string; page?: number; per_page?: number } = {}) =>
    apiClient<ApiResponse<AdminBusinessRow[]>>(`/superadmin/ai/businesses${query(params)}`),
  getBusinessUsage: async (businessId: string) => (await apiClient<ApiResponse<BusinessAiUsageDetail>>(`/superadmin/businesses/${businessId}/ai/usage`)).data,
  updateProvider: async (businessId: string, payload: { provider_mode: 'managed' | 'business_api'; selected_model_id: string | null }) =>
    (await apiClient<ApiResponse<ProviderConfiguration>>(`/superadmin/businesses/${businessId}/ai/provider`, { method: 'PATCH', body: JSON.stringify(payload) })).data,
  updateBilling: async (businessId: string, payload: BillingConfigurationInput) =>
    (await apiClient<ApiResponse<BillingSnapshot>>(`/superadmin/businesses/${businessId}/ai/billing`, { method: 'PATCH', body: JSON.stringify(payload) })).data,
  saveCredential: async (businessId: string, apiKey: string) =>
    (await apiClient<ApiResponse<CredentialState>>(`/superadmin/businesses/${businessId}/ai/credential`, { method: 'PUT', body: JSON.stringify({ api_key: apiKey }) })).data,
  removeCredential: async (businessId: string) =>
    (await apiClient<ApiResponse<CredentialState>>(`/superadmin/businesses/${businessId}/ai/credential`, { method: 'DELETE' })).data,
  addBudget: async (businessId: string, payload: { amount: string; entry_type: 'top_up' | 'adjustment'; notes?: string; reference?: string }) =>
    apiClient<ApiResponse<{ id: string; amount_minor: number; currency: string; entry_type: string; reference: string | null; created_at: string }>>(`/superadmin/businesses/${businessId}/ai/budget-entries`, { method: 'POST', body: JSON.stringify(payload) }),
  getModels: async () => (await apiClient<ApiResponse<AiModel[]>>('/superadmin/ai/models')).data,
  getManagedFee: async () => (await apiClient<ApiResponse<{ percent: string }>>('/superadmin/ai/settings/managed-fee')).data,
  updateManagedFee: async (percent: string) => (await apiClient<ApiResponse<{ percent: string }>>('/superadmin/ai/settings/managed-fee', { method: 'PATCH', body: JSON.stringify({ percent }) })).data,
  getFx: async (page = 1) => apiClient<ApiResponse<FxSnapshot[]>>(`/superadmin/ai/fx?page=${page}`),
  getStatements: async (filters: StatementFilters = {}) => apiClient<ApiResponse<BillingStatement[]>>(`/superadmin/ai/statements${query(filters as Record<string, string | number | undefined>)}`),
  getStatement: async (statementId: string) => (await apiClient<ApiResponse<BillingStatement>>(`/superadmin/ai/statements/${statementId}`)).data,
  recordCollection: async (businessId: string, statementId: string, payload: { amount_minor: number; payment_method?: string; reference?: string; notes?: string }) =>
    (await apiClient<ApiResponse<BillingStatement>>(`/superadmin/businesses/${businessId}/ai/statements/${statementId}/collections`, { method: 'POST', body: JSON.stringify(payload) })).data,
  reverseCollection: async (businessId: string, statementId: string, collectionId: string, reason: string) =>
    (await apiClient<ApiResponse<BillingStatement>>(`/superadmin/businesses/${businessId}/ai/statements/${statementId}/collections/${collectionId}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  waive: async (businessId: string, statementId: string, reason: string) =>
    (await apiClient<ApiResponse<BillingStatement>>(`/superadmin/businesses/${businessId}/ai/statements/${statementId}/waive`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  voidStatement: async (businessId: string, statementId: string, reason: string) =>
    (await apiClient<ApiResponse<BillingStatement>>(`/superadmin/businesses/${businessId}/ai/statements/${statementId}/void`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
};
