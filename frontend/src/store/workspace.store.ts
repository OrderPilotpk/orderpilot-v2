import { create } from 'zustand';
import { Workspace, BusinessVertical, User } from '../types';
import { useNotificationStore } from './notification.store';

export type WorkspaceStatus = 'idle' | 'loading' | 'ready' | 'error';

interface WorkspaceState {
  workspaceStatus: WorkspaceStatus;
  workspaceError: string | null;
  currentWorkspace: Workspace;
  currentUser: User;
  onboardingDraft: Partial<Workspace> & { step?: number; businessType?: BusinessVertical };
  setWorkspaceStatus: (status: WorkspaceStatus, error?: string | null) => void;
  setWorkspace: (workspace: Partial<Workspace>) => void;
  setUser: (user: Partial<User>) => void;
  setVertical: (vertical: BusinessVertical) => void;
  clearWorkspace: () => void;
  updateOnboardingDraft: (draft: Partial<WorkspaceState['onboardingDraft']>) => void;
  resetOnboardingDraft: () => void;
  clearAuth: () => void;
}

const defaultUser: User = {
  id: '',
  name: '',
  email: '',
  role: 'owner',
  avatarUrl: '',
  is_superadmin: false,
};

export const defaultWorkspace: Workspace = {
  id: '',
  name: '',
  slug: '',
  vertical: '' as any,
  city: '',
  area: '',
  address: '',
  phone: '',
  whatsappPhone: '',
  whatsappConnected: false,
  currency: '',
  timezone: '',
  prepTimeMinutes: undefined,
  deliveryFee: null,
  minOrder: null,
  logoUrl: null,
  features: {
    broadcast: false,
  },
};

export const useWorkspaceStore = create<WorkspaceState>((set) => ({
  workspaceStatus: 'idle',
  workspaceError: null,
  currentWorkspace: defaultWorkspace,
  currentUser: defaultUser,
  onboardingDraft: {
    step: 1,
    businessType: 'restaurant',
    city: '',
  },
  setWorkspaceStatus: (status, error = null) =>
    set({
      workspaceStatus: status,
      workspaceError: error,
    }),
  setWorkspace: (updates) =>
    set((state) => ({
      currentWorkspace: { ...state.currentWorkspace, ...updates },
    })),
  setUser: (updates) =>
    set((state) => ({
      currentUser: { ...state.currentUser, ...updates },
    })),
  clearWorkspace: () =>
    set({
      currentWorkspace: defaultWorkspace,
      workspaceStatus: 'loading',
      workspaceError: null,
    }),
  clearAuth: () => {
    localStorage.removeItem('orderpilot_session_active');
    localStorage.removeItem('orderpilot_token');
    localStorage.removeItem('orderpilot_business_id');
    localStorage.removeItem('orderpilot_impersonating_from_admin');
    localStorage.removeItem('orderpilot_impersonated_business_name');
    localStorage.removeItem('orderpilot_notifications_store');
    useNotificationStore.getState().resetStore();
    set({
      currentWorkspace: defaultWorkspace,
      currentUser: defaultUser,
      workspaceStatus: 'idle',
      workspaceError: null,
    });
  },

  setVertical: (vertical) =>
    set((state) => ({
      currentWorkspace: { ...state.currentWorkspace, vertical },
    })),
  updateOnboardingDraft: (draft) =>
    set((state) => ({
      onboardingDraft: { ...state.onboardingDraft, ...draft },
    })),
  resetOnboardingDraft: () =>
    set({
      onboardingDraft: { step: 1, businessType: 'restaurant', city: '' },
    }),
}));
