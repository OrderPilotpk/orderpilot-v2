import { apiClient } from './http';
import { User, BusinessVertical, AccessStatus } from '../types';
import { queryClient } from '../app/providers';
import { useNotificationStore } from '../store/notification.store';
import { useUIStore } from '../store/ui.store';

export function purgeTenantState() {
  try {
    queryClient.clear();
  } catch {
    // ignore in environments without QueryClient initialized
  }
  try {
    useNotificationStore.getState().resetStore();
  } catch {
    // ignore
  }
  try {
    const ui = useUIStore.getState();
    ui.closeOrderDetail();
    ui.closeCustomerDetail();
    ui.closeBookingDetail();
    ui.closeAppointmentDetail();
    ui.closeInquiryDetail();
  } catch {
    // ignore
  }
}

interface LoginApiResponse {
  data: {
    user: {
      id: string;
      name: string;
      email: string;
      phone?: string | null;
      avatar_url?: string | null;
      is_superadmin?: boolean;
    };
    business?: {
      id: string;
      name: string;
      type: BusinessVertical;
      currency: string;
      timezone: string;
      features?: Record<string, boolean>;
    } | null;
    token: string;
    two_factor_required?: boolean;
    challenge?: string;
  };
}

interface MeApiResponse {
  data: {
    user: {
      id: string;
      name: string;
      email: string;
      role?: any;
      phone?: string | null;
      avatar_url?: string | null;
      avatarUrl?: string | null;
      is_superadmin?: boolean;
      two_factor_enabled?: boolean;
      two_factor_setup_required?: boolean;
    };
    businesses: Array<{
      id: string;
      name: string;
      type: BusinessVertical;
      role: string;
      currency: string;
      features?: Record<string, boolean>;
      /** Absent when the backend does not report it: callers must not guess a billing mode or a funded state. */
      access?: AccessStatus | null;
    }>;
  };
}

let inFlightMeRequest: Promise<{
  user: { id: string; name: string; email: string; phone?: string | null; role: any; avatarUrl: string; is_superadmin: boolean; two_factor_setup_required: boolean };
  businesses: MeApiResponse['data']['businesses'];
}> | null = null;

export const authApi = {
  signup: async (payload: {
    name: string;
    email: string;
    password: string;
    phone?: string;
    business_name?: string;
    business_type?: string;
    requested_plan?: string;
    /** Monthly onboarding only (the sign-up page sends these only while the backend reports the control on). */
    plan_slug?: string;
    plan_version?: number;
    price_minor?: number;
    pricing_consent?: boolean;
    pricing_terms_version?: string;
    /** Pay-as-you-go choice: commercial_model 'payg' with the terms fingerprint the applicant was shown. */
    commercial_model?: 'payg';
    payg_terms_version?: string;
    city?: string;
    area?: string;
    cuisine?: string;
    prep_time?: number;
    delivery?: boolean;
    takeaway?: boolean;
    dine_in?: boolean;
    address?: string;
    timezone?: string;
    currency?: string;
    hours?: Array<{
      day_of_week: number;
      open_time: string;
      close_time: string;
      is_closed?: boolean;
    }>;
  }) => {
    const res = await apiClient<any>('/auth/signup', {
      method: 'POST',
      body: JSON.stringify(payload),
    });

    const { token, user, business, approval_pending, message } = res.data;

    if (token) {
      localStorage.setItem('orderpilot_session_active', 'true');
    }
    localStorage.removeItem('orderpilot_token');
    if (business?.id) {
      localStorage.setItem('orderpilot_business_id', business.id);
    }

    return {
      token,
      approval_pending: Boolean(approval_pending),
      message,
      user: {
        id: user.id,
        name: user.name,
        email: user.email,
        phone: user.phone,
        role: 'owner' as const,
        avatarUrl: user.avatar_url || '',
      },
      business,
    };
  },

  login: async (email: string, password: string, rememberMe = true) => {
    const res = await apiClient<LoginApiResponse>('/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password, remember_me: rememberMe }),
    });

    // A superadmin with an authenticator gets no session yet: only a ticket to present with the code.
    if (res.data.two_factor_required && res.data.challenge) {
      return { twoFactorRequired: true as const, challenge: res.data.challenge };
    }

    return authApi.finishLogin(res.data);
  },

  verifyTwoFactor: async (challenge: string, code: string) => {
    const res = await apiClient<LoginApiResponse>('/auth/2fa/verify', {
      method: 'POST',
      body: JSON.stringify({ challenge, code }),
    });

    return authApi.finishLogin(res.data);
  },

  twoFactorSetup: async () => {
    const res = await apiClient<{ data: { secret: string; otpauth_uri: string } }>('/auth/2fa/setup', { method: 'POST' });
    return res.data;
  },

  twoFactorEnable: async (code: string) => {
    const res = await apiClient<{ data: { recovery_codes: string[] } }>('/auth/2fa/enable', {
      method: 'POST',
      body: JSON.stringify({ code }),
    });
    return res.data.recovery_codes;
  },

  finishLogin: (data: LoginApiResponse['data']) => {
    const { token, user, business } = data;
    const isSuperAdmin = Boolean(user?.is_superadmin);

    purgeTenantState();

    if (token) {
      localStorage.setItem('orderpilot_session_active', 'true');
    }
    localStorage.removeItem('orderpilot_token');
    if (isSuperAdmin || !business?.id) {
      localStorage.removeItem('orderpilot_business_id');
      localStorage.removeItem('orderpilot_impersonating_from_admin');
      localStorage.removeItem('orderpilot_impersonated_business_name');
    } else {
      localStorage.setItem('orderpilot_business_id', business.id);
    }

    return {
      twoFactorRequired: false as const,
      token,
      user: {
        id: user.id,
        name: user.name,
        email: user.email,
        phone: user.phone,
        role: 'owner' as const,
        avatarUrl: user.avatar_url || '',
        is_superadmin: isSuperAdmin,
      },
      business,
    };
  },

  forgotPassword: async (email: string) => {
    const res = await apiClient<{ data: { success: boolean; message: string; reset_code?: string | null } }>(
      '/auth/forgot-password',
      {
        method: 'POST',
        body: JSON.stringify({ email }),
      }
    );
    return res.data;
  },

  resetPassword: async (payload: { email: string; token: string; password: string }) => {
    const res = await apiClient<{ data: { message: string } }>('/auth/reset-password', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    return res.data;
  },

  me: () => {
    if (inFlightMeRequest) return inFlightMeRequest;

    const request = (async () => {
      const res = await apiClient<MeApiResponse>('/auth/me');
      const { user, businesses } = res.data;

      const storedBizId = localStorage.getItem('orderpilot_business_id');
      const activeBiz = businesses && businesses.length > 0
        ? (businesses.find((b) => b.id === storedBizId) || businesses[0])
        : null;

      return {
        user: {
          id: user.id,
          name: user.name,
          email: user.email,
          phone: user.phone,
          role: (activeBiz?.role || 'owner') as any,
          avatarUrl: user.avatar_url || '',
          is_superadmin: Boolean(user.is_superadmin),
          two_factor_setup_required: Boolean(user.two_factor_setup_required),
        },
        businesses,
      };
    })();

    inFlightMeRequest = request.finally(() => {
      inFlightMeRequest = null;
    });
    return inFlightMeRequest;
  },

  logout: async () => {
    try {
      await apiClient('/auth/logout', { method: 'POST' });
    } catch {
      // Ignore network/server errors during logout
    } finally {
      localStorage.removeItem('orderpilot_session_active');
      localStorage.removeItem('orderpilot_token');
      localStorage.removeItem('orderpilot_business_id');
      localStorage.removeItem('orderpilot_impersonating_from_admin');
      localStorage.removeItem('orderpilot_impersonated_business_name');
      purgeTenantState();
    }
  },

  updateProfile: async (data: { name?: string; email?: string; phone?: string; current_password?: string; new_password?: string }) => {
    const res = await apiClient<any>('/auth/me', {
      method: 'PATCH',
      body: JSON.stringify(data),
    });
    return res.data;
  },

  /** Optional e-mails (today: the getting-started emails). true = the person receives them. */
  getEmailPreferences: async (): Promise<{ onboarding: boolean }> => {
    const res = await apiClient<any>('/auth/me/email-preferences');
    return { onboarding: Boolean(res.data?.onboarding) };
  },

  setEmailPreferences: async (prefs: { onboarding: boolean }): Promise<{ onboarding: boolean }> => {
    const res = await apiClient<any>('/auth/me/email-preferences', { method: 'PUT', body: JSON.stringify(prefs) });
    return { onboarding: Boolean(res.data?.onboarding) };
  },

  verifyEmail: async (id: string, hash: string, expires: string, signature: string) => {
    const res = await apiClient<{ data: { verified: boolean; message: string } }>(
      `/auth/email/verify/${id}/${hash}?expires=${encodeURIComponent(expires)}&signature=${encodeURIComponent(signature)}`,
      { method: 'POST' }
    );
    return res.data;
  },

  /** Sign-up step check: whether the email or WhatsApp number is already registered (same rules as the sign-up). */
  checkSignupAvailability: async (fields: { email?: string; phone?: string }) => {
    const res = await apiClient<{ data: { email?: { available: boolean; message?: string }; phone?: { available: boolean; message?: string } } }>(
      '/auth/signup/availability',
      { method: 'POST', body: JSON.stringify(fields) },
    );
    return res.data;
  },

  resendVerificationEmail: async (email: string) => {
    const res = await apiClient<{ data: { message: string } }>('/auth/email/resend', {
      method: 'POST',
      body: JSON.stringify({ email }),
    });
    return res.data;
  },

  getToken: () => null,
  getBusinessId: () => localStorage.getItem('orderpilot_business_id'),
  isAuthenticated: () => Boolean(localStorage.getItem('orderpilot_session_active')),
};

