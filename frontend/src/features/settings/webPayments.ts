// Single place that maps the "offer online payments on my web menu" switch to the API.
// Contract: payment_settings.web_online_payments_enabled (boolean). Absent means ON.
// If the backend field name or casing differs, change WEB_ONLINE_PAYMENTS_KEY only.
import type { PaymentSettings } from '../../types';

export const WEB_ONLINE_PAYMENTS_KEY = 'web_online_payments_enabled' as const;

/** Reads the saved switch. Anything that is not an explicit false counts as ON. */
export function readWebOnlinePayments(ps: Partial<PaymentSettings> | null | undefined): boolean {
  const raw = (ps as Record<string, unknown> | null | undefined)?.[WEB_ONLINE_PAYMENTS_KEY];
  return raw === undefined || raw === null ? true : Boolean(raw);
}

/** The fragment to merge into the payment_settings payload. */
export function writeWebOnlinePayments(value: boolean): Record<string, boolean> {
  return { [WEB_ONLINE_PAYMENTS_KEY]: value };
}

export interface WebMenuMethodState {
  jazzcash: boolean;
  easypaisa: boolean;
  bank: boolean;
}

/** Short summary line for the top of the Payments section. */
export function webMenuSummary(switchOn: boolean, m: WebMenuMethodState): string {
  const parts = ['cash'];
  if (switchOn) {
    if (m.jazzcash) parts.push('JazzCash');
    if (m.easypaisa) parts.push('EasyPaisa');
    if (m.bank) parts.push('bank transfer');
  }
  return parts.length === 1 ? 'Web menu: cash only' : `Web menu: ${parts.join(', ')}`;
}
