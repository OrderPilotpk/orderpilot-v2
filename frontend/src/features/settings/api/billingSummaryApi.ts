import { apiClient } from '../../../api/http';
import type { EntitlementState } from '../../../types';

/**
 * Phase 8: GET /billing/summary — ONE read-only snapshot of the restaurant's PAYG billing, as Laravel decided it. Amounts are
 * integer paisa. The dashboard only displays it; it never derives access, prices, fees or grace lengths of its own.
 */
export type CommercialAccessState = 'healthy' | 'grace' | 'paused' | 'not_applicable';

export interface CommercialAccessSnapshot {
  state: CommercialAccessState | string;
  reason_code: string;
  /** True only while the policy is really applied (enforce mode with a configured grace length). */
  enforced: boolean;
  grace_started_at: string | null;
  grace_ends_at: string | null;
  public_ordering: { table_qr?: boolean; web?: boolean };
}

export interface BillingSummaryEntitlement {
  feature: string;
  name: string;
  state: EntitlementState;
  allowed: boolean;
  source: string;
  reason_code: string | null;
  addon_sku: string | null;
  ends_at: string | null;
}

export interface AddonPeriod {
  sku: string;
  kind: 'purchase' | 'renewal' | string;
  amount_minor: number;
  currency: string;
  period_starts_at: string;
  period_ends_at: string;
  active: boolean;
}

export interface BillingSummary {
  server_time: string;
  billing_model: 'payg' | 'legacy_weekly';
  timezone: string;
  trial: { state: 'active' | 'ended' | 'none'; started_at: string | null; ends_at: string | null };
  ai_orders: { new_orders_permitted: boolean; reason_code: string };
  commercial_access?: CommercialAccessSnapshot | null;
  entitlements: BillingSummaryEntitlement[];
  addon_purchases_enabled: boolean;
  addon_periods: AddonPeriod[];
  wallet: { currency: string; balance_minor: number; reserved_minor: number; available_minor: number; pending_topups: number } | null;
}

export const billingSummaryApi = {
  get: async (): Promise<BillingSummary> => (await apiClient<{ data: BillingSummary }>('/billing/summary')).data,
};
