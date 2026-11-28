import { apiClient } from '../../../api/http';

/**
 * GET /billing/notifications — the restaurant's in-app billing notices (owner and manager, read-only). Laravel decides everything:
 * the list is empty unless notifications are switched on, and the wording is rendered server-side from the approved copy. The
 * dashboard only displays it.
 */
export type PaygNoticeKind = 'payg_trial_d4' | 'payg_trial_d2' | 'payg_trial_ended' | 'payg_wallet_spent_50' | 'payg_wallet_spent_90' | 'payg_wallet_insufficient' | 'payg_access_grace' | 'payg_access_paused' | 'payg_access_recovered' | 'payg_meta_allowance_80' | 'payg_meta_allowance_100';
export type PaygNoticeWalletState = 'funded' | 'unfunded' | 'unknown';

export interface PaygNotice {
  id: string;
  kind: PaygNoticeKind | string;
  occurred_at: string | null;
  /** Rendered, approved wording (English). */
  title: string;
  message: string;
  /** The restaurant's IANA time zone, for displaying dates. */
  timezone: string | null;
  trial_ends_at: string | null;
  wallet_state: PaygNoticeWalletState;
  /** False once the notice no longer describes the present (shown as an earlier notice). */
  applies: boolean;
}

export const paygNotificationsApi = {
  list: async (): Promise<PaygNotice[]> => (await apiClient<{ data: PaygNotice[] }>('/billing/notifications')).data ?? [],
};

export const paygNotificationsKey = (workspaceId: string | undefined) => ['payg-notifications', workspaceId];
