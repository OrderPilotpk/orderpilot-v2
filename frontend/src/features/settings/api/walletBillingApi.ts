import { apiClient } from '../../../api/http';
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
}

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
