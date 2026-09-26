import { apiClient } from './http';
import { User, BusinessVertical } from '../types';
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
    };
    businesses: Array<{
      id: string;
      name: string;
      type: BusinessVertical;
      role: string;
      currency: string;
      features?: Record<string, boolean>;
    }>;
  };
}

let inFlightMeRequest: Promise<{
  user: { id: string; name: string; email: string; phone?: string | null; role: any; avatarUrl: string; is_superadmin: boolean };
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
  }) => {
    const res = await apiClient<any>('/auth/signup', {
      method: 'POST',
      body: JSON.stringify(payload),
    });

    const { token, user, business, approval_pending, message } = res.data;

    if (token) {
      localStorage.setItem('orderpilot_token', token);
    }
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

  login: async (email: string, password: string) => {
    const res = await apiClient<LoginApiResponse>('/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    });

    const { token, user, business } = res.data;
    const isSuperAdmin = Boolean(user?.is_superadmin);

    purgeTenantState();

    if (token) {
      localStorage.setItem('orderpilot_token', token);
    }
    if (isSuperAdmin || !business?.id) {
      localStorage.removeItem('orderpilot_business_id');
      localStorage.removeItem('orderpilot_impersonating_from_admin');
      localStorage.removeItem('orderpilot_impersonated_business_name');
    } else {
      localStorage.setItem('orderpilot_business_id', business.id);
    }

    return {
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
      return {
        user: {
          id: user.id,
          name: user.name,
          email: user.email,
          phone: user.phone,
          role: (businesses[0]?.role || 'owner') as any,
          avatarUrl: user.avatar_url || '',
          is_superadmin: Boolean(user.is_superadmin),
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

  getToken: () => localStorage.getItem('orderpilot_token'),
  getBusinessId: () => localStorage.getItem('orderpilot_business_id'),
  isAuthenticated: () => Boolean(localStorage.getItem('orderpilot_token')),
};

