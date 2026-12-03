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
  /**
   * Independent proof (from Meta) that the restaurant owns the Messaging account billed for this number. The backend does not send it
   * yet: until it does, no "Open Meta Billing" action is offered, because `meta_bills` alone is only an OrderPilot classification.
   */
  ownership_verified?: boolean;
  /** Service messages OrderPilot itself sent from this number in the period (counted the moment Meta accepts each one). */
  sent_by_orderpilot?: number;
  /** Meta's delivery reports as they reach OrderPilot: when the last one came in and how many in the last hour. */
  delivery_reports?: { last_received_at: string | null; last_hour: number } | null;
  /**
   * Meta's own counts (pricing analytics, read every hour) merged in by the server: per category the larger of Meta's figure and the
   * delivery-report count. `covered` means Meta's figures cover the whole period; `failing` means the last read from Meta failed.
   * Absent or null when Meta has not been read for this number.
   */
  meta?: {
    covered: boolean;
    synced_at: string | null;
    data_until: string | null;
    cost_reported: boolean;
    failing: boolean;
    free_tier_service: number;
    free_entry_point: number;
  } | null;
}

export interface WhatsAppUsage {
  period: { start: string; end: string; semantics: string };
  numbers: WhatsAppNumberUsage[];
  evidence_coverage: { status: string; complete: boolean; note: string | null };
  charged_to_wallet: false;
  note: string;
}

export interface UtcMonth { start: string; end: string; key: string }

export const whatsappUsageApi = {
  /**
   * Without a period the SERVER picks its own current UTC calendar month (WhatsAppUsageController), so "this month" never
   * depends on the device clock. With a period, exactly that [start, end).
   */
  get: async (period?: { start: string; end: string }): Promise<WhatsAppUsage> => {
    const query = period ? `?period_start=${encodeURIComponent(period.start)}&period_end=${encodeURIComponent(period.end)}` : '';
    return (await apiClient<{ data: WhatsAppUsage }>(`/billing/whatsapp-usage${query}`)).data;
  },
};

/** "YYYY-MM" of a UTC instant (the key of `free_service_allowance`). */
export function utcMonthKey(iso: string): string {
  const d = new Date(iso);
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`;
}

/** The UTC calendar month `offset` months before the month that starts at `periodStartIso` (a server-reported period start). */
export function utcMonthBefore(periodStartIso: string, offset = 1): UtcMonth {
  const ref = new Date(periodStartIso);
  const start = new Date(Date.UTC(ref.getUTCFullYear(), ref.getUTCMonth() - offset, 1));
  const end = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + 1, 1));
  return { start: start.toISOString(), end: end.toISOString(), key: utcMonthKey(start.toISOString()) };
}

/** Query keys: the server's current month, and one pinned month. */
export const whatsappUsageCurrentKey = (workspaceId: string | undefined) => ['whatsapp-usage', workspaceId, 'current'];
export const whatsappUsageMonthKey = (workspaceId: string | undefined, monthKey: string) => ['whatsapp-usage', workspaceId, monthKey];
