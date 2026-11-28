import { apiBlob, apiClient } from '../../../api/http';
import { decimalToMinor, type CommercialReceivingAccount } from './commercialBillingApi';

export { decimalToMinor };

/** Amounts are integer minor units (paisa). */
export interface WalletOverview {
  wallet: { currency: string; balance_minor: number; reserved_minor: number; available_minor: number };
  minimum_topup_minor: number;
  payment_methods: string[];
  pending_topups: number;
}

export type WalletTopUpStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed' | string;

export interface WalletTopUp {
  id: string;
  amount_minor: number;
  currency: string;
  payment_method: string;
  reference: string;
  status: WalletTopUpStatus;
  notes: string | null;
  submitted_at: string | null;
  verified_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  reversed_at: string | null;
  reversal_reason: string | null;
  /** Phase 8: true only when a proof file is recorded; the file itself is served by an owner/manager-only endpoint. */
  has_proof?: boolean;
}

/** One ledger row of the restaurant's own wallet (Phase 8 adds the restaurant's own references). Amounts in paisa. */
export interface WalletLedgerRow {
  id: string;
  type: 'credit' | 'reservation' | 'reservation_adjustment' | 'debit' | 'release' | 'reversal' | string;
  amount_minor: number;
  balance_delta_minor: number;
  reserved_delta_minor: number;
  balance_after_minor: number;
  currency: string;
  source_type: 'wallet_topup' | 'restaurant_order' | 'addon_purchase' | string;
  source_id: string;
  order_number?: string | null;
  reference?: string | null;
  reverses_transaction_id?: string | null;
  reason: string | null;
  created_at: string | null;
}

export type WalletLedgerKind = 'all' | 'commissions' | 'topups' | 'holds' | 'addons';
export type PageMeta = { current_page: number; last_page: number; per_page: number; total: number };

interface ApiResponse<T> {
  data: T;
  meta?: { current_page: number; last_page: number; per_page: number; total: number };
}

export interface SubmitWalletTopUpInput {
  amountMinor: number;
  paymentMethod: string;
  reference: string;
  idempotencyKey: string;
  file: File;
  notes?: string;
}

/** The largest single top-up the server accepts (PKR 1,000,000, in paisa). */
export const TOPUP_MAX_MINOR = 100_000_000;

/** The proof the backend accepts: one file of at most 10 MB, as an image or a PDF. */
export const TOPUP_PROOF_MAX_BYTES = 10 * 1024 * 1024;
export const TOPUP_PROOF_ACCEPT = 'image/jpeg,image/png,image/webp,application/pdf';
const TOPUP_PROOF_TYPES = TOPUP_PROOF_ACCEPT.split(',');

/** A message when the file cannot be accepted, otherwise null. */
export function validateTopUpProof(file: File | null): string | null {
  if (!file) return 'Attach the payment proof (a screenshot, photo or PDF).';
  if (file.size > TOPUP_PROOF_MAX_BYTES) return 'The proof file is larger than 10 MB.';
  if (!TOPUP_PROOF_TYPES.includes(file.type)) return 'The proof must be a JPG, PNG, WebP or PDF file.';
  return null;
}

/** Formats integer paisa as PKR, e.g. 1234500 -> "Rs. 12,345.00". Never goes through floating-point division of money. */
export function formatPkrMinor(minor: number): string {
  const negative = minor < 0;
  const abs = Math.abs(Math.trunc(minor));
  const whole = Math.floor(abs / 100).toLocaleString('en-PK');
  const fraction = String(abs % 100).padStart(2, '0');
  return `${negative ? '-' : ''}Rs. ${whole}.${fraction}`;
}

export const walletBillingApi = {
  getOverview: async (): Promise<WalletOverview> => (await apiClient<ApiResponse<WalletOverview>>('/billing/wallet')).data,

  getTopUps: async (page = 1): Promise<{ data: WalletTopUp[]; meta: NonNullable<ApiResponse<unknown>['meta']> }> => {
    const response = await apiClient<ApiResponse<WalletTopUp[]>>(`/billing/wallet/topups?page=${page}&per_page=10`);
    return { data: response.data, meta: response.meta || { current_page: page, last_page: page, per_page: 10, total: response.data.length } };
  },

  getTransactions: async (page = 1, kind: WalletLedgerKind = 'all', perPage = 20): Promise<{ data: WalletLedgerRow[]; meta: PageMeta }> => {
    const response = await apiClient<ApiResponse<WalletLedgerRow[]>>(`/billing/wallet/transactions?page=${page}&per_page=${perPage}&kind=${kind}`);
    return { data: response.data, meta: response.meta || { current_page: page, last_page: page, per_page: perPage, total: response.data.length } };
  },

  /** The proof file of one of this restaurant's own top-ups (authorized server-side; 404 when the file is not available). */
  getTopUpProof: (topUpId: string): Promise<Blob> => apiBlob(`/billing/wallet/topups/${encodeURIComponent(topUpId)}/proof`),

  getReceivingAccounts: async (): Promise<CommercialReceivingAccount[]> =>
    (await apiClient<ApiResponse<CommercialReceivingAccount[]>>('/billing/receiving-accounts')).data,

  /** Sends the claim as multipart. The wallet is credited only after a SuperAdmin verifies it; this never changes the balance. */
  submitTopUp: async (input: SubmitWalletTopUpInput): Promise<WalletTopUp> => {
    const form = new FormData();
    form.append('amount_minor', String(input.amountMinor));
    form.append('payment_method', input.paymentMethod);
    form.append('reference', input.reference);
    form.append('idempotency_key', input.idempotencyKey);
    form.append('file', input.file);
    if (input.notes) form.append('notes', input.notes);

    return (await apiClient<ApiResponse<WalletTopUp>>('/billing/wallet/topups', { method: 'POST', body: form })).data;
  },
};
