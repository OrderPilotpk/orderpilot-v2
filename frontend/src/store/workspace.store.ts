import { create } from 'zustand';
import { Workspace, BusinessVertical, User, AccessStatus } from '../types';
import { purgeTenantState } from '../api/auth.api';

export type WorkspaceStatus = 'idle' | 'loading' | 'ready' | 'error';

export interface WorkspaceMembership {
  id: string;
  name?: string;
  type?: BusinessVertical;
  role: string;
  currency?: string;
  features?: Record<string, boolean>;
  /** Access status of THIS business, as last reported by /auth/me. Replaced wholesale on every refresh and cleared with the memberships. */
  access?: AccessStatus | null;
}

/** The access status of the business currently open, or null when it is unknown. Never falls back to another business. */
export function selectCurrentAccess(state: { currentWorkspace: { id: string }; businesses: WorkspaceMembership[] }): AccessStatus | null {
  if (!state.currentWorkspace.id) return null;
  return state.businesses.find((b) => b.id === state.currentWorkspace.id)?.access ?? null;
}

interface WorkspaceState {
  workspaceStatus: WorkspaceStatus;
  workspaceError: string | null;
  currentWorkspace: Workspace;
  currentUser: User;
  businesses: WorkspaceMembership[];
  onboardingDraft: Partial<Workspace> & { step?: number; businessType?: BusinessVertical };
  setWorkspaceStatus: (status: WorkspaceStatus, error?: string | null) => void;
  setWorkspace: (workspace: Partial<Workspace>) => void;
  setUser: (user: Partial<User>) => void;
  setBusinesses: (businesses: WorkspaceMembership[]) => void;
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
  businesses: [],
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
    set((state) => {
      const nextWorkspace = { ...state.currentWorkspace, ...updates };
      const matchedBiz = state.businesses?.find((b) => b.id === nextWorkspace.id);
      return {
        currentWorkspace: nextWorkspace,
        currentUser: {
          ...state.currentUser,
          role: (matchedBiz && matchedBiz.role ? matchedBiz.role : '') as any,
        },
      };
    }),
  setUser: (updates) =>
    set((state) => ({
      currentUser: { ...state.currentUser, ...updates },
    })),
  setBusinesses: (businesses) =>
    set((state) => {
      const matchedBiz = businesses.find((b) => b.id === state.currentWorkspace.id);
      return {
        businesses,
        currentUser: {
          ...state.currentUser,
          role: (matchedBiz && matchedBiz.role ? matchedBiz.role : '') as any,
        },
      };
    }),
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
    purgeTenantState();
    set({
      currentWorkspace: defaultWorkspace,
      currentUser: defaultUser,
      businesses: [],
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
