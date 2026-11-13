import { apiClient } from '../../../api/http';

/**
 * Phase 5 GET /billing/whatsapp-usage: the restaurant's own WhatsApp usage per business number, from Meta's delivery reports.
 * Charges are ESTIMATES from Meta's published rates (decimal strings per currency); Meta's invoice is final, and nothing here is
 * ever charged to the OrderPilot wallet (`charged_to_wallet: false`).
 */
export interface WhatsAppAllowanceMonth {
  allowance_limit: number;
  service_delivered: number;
  allowance_used: number;
  allowance_remaining: number;
  evidence_complete: boolean;
}

export interface WhatsAppNumberUsage {
  phone_number_id: string;
  delivered: number;
  delivered_by_category: Record<string, number>;
  free: number;
  free_by_reason: Record<string, number>;
  billable: number;
  billable_by_category: Record<string, number>;
  unknown_pricing: number;
  conflicting_pricing: number;
  failed_not_delivered: number;
  /** Keyed by calendar month "YYYY-MM" (UTC, as Meta counts it). */
  free_service_allowance: Record<string, WhatsAppAllowanceMonth>;
  estimated_meta_charges: Record<string, string>;
  estimated_complete: boolean;
  meta_bills: 'you_directly' | 'orderpilot' | 'not_confirmed' | string;
}

export interface WhatsAppUsage {
  period: { start: string; end: string; semantics: string };
  numbers: WhatsAppNumberUsage[];
  evidence_coverage: { status: string; complete: boolean; note: string | null };
  charged_to_wallet: false;
  note: string;
}

export const whatsappUsageApi = {
  get: async (periodStart: string, periodEnd: string): Promise<WhatsAppUsage> =>
    (await apiClient<{ data: WhatsAppUsage }>(`/billing/whatsapp-usage?period_start=${encodeURIComponent(periodStart)}&period_end=${encodeURIComponent(periodEnd)}`)).data,
};

/** The UTC calendar month containing `now` (offset 0) or `offset` months before it, as [start, end) ISO strings and its key. */
export function utcMonth(now: Date, offset = 0): { start: string; end: string; key: string } {
  const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - offset, 1));
  const end = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + 1, 1));
  const key = `${start.getUTCFullYear()}-${String(start.getUTCMonth() + 1).padStart(2, '0')}`;
  return { start: start.toISOString(), end: end.toISOString(), key };
}
