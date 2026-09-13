import { apiClient } from './http';
import { User, BusinessVertical } from '../types';

interface LoginApiResponse {
  data: {
    user: {
      id: string;
      name: string;
      email: string;
      phone?: string | null;
      avatar_url?: string | null;
    };
    business?: {
      id: string;
      name: string;
      type: BusinessVertical;
      currency: string;
      timezone: string;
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
      phone?: string | null;
      avatar_url?: string | null;
    };
    businesses: Array<{
      id: string;
      name: string;
      type: BusinessVertical;
      role: string;
      currency: string;
    }>;
  };
}

export const authApi = {
  login: async (email: string, password: string) => {
    const res = await apiClient<LoginApiResponse>('/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    });

    const { token, user, business } = res.data;

    if (token) {
      localStorage.setItem('orderpilot_token', token);
    }
    if (business?.id) {
      localStorage.setItem('orderpilot_business_id', business.id);
    }

    return {
      token,
      user: {
        id: user.id,
        name: user.name,
        email: user.email,
        role: 'owner' as const,
        avatarUrl: user.avatar_url || '',
      },
      business,
    };
  },

  me: async () => {
    const res = await apiClient<MeApiResponse>('/auth/me');
    const { user, businesses } = res.data;

    return {
      user: {
        id: user.id,
        name: user.name,
        email: user.email,
        role: (businesses[0]?.role || 'owner') as any,
        avatarUrl: user.avatar_url || '',
      },
      businesses,
    };
  },

  logout: async () => {
    try {
      await apiClient('/auth/logout', { method: 'POST' });
    } catch {
      // Ignore network/server errors during logout
    } finally {
      localStorage.removeItem('orderpilot_token');
      localStorage.removeItem('orderpilot_business_id');
    }
  },

  updateProfile: async (data: { name?: string; email?: string; current_password?: string; new_password?: string }) => {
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
