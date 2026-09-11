import { create } from 'zustand';
import { Workspace, BusinessVertical, User } from '../types';

interface WorkspaceState {
  currentWorkspace: Workspace;
  currentUser: User;
  onboardingDraft: Partial<Workspace> & { step?: number; businessType?: BusinessVertical };
  setWorkspace: (workspace: Partial<Workspace>) => void;
  setUser: (user: Partial<User>) => void;
  setVertical: (vertical: BusinessVertical) => void;
  updateOnboardingDraft: (draft: Partial<WorkspaceState['onboardingDraft']>) => void;
  resetOnboardingDraft: () => void;
  clearAuth: () => void;
}

const defaultUser: User = {
  id: 'usr_1',
  name: 'Ali Raza',
  email: 'ali@burgerhousehyd.pk',
  role: 'owner',
  avatarUrl: '',
};

const defaultWorkspace: Workspace = {
  id: 'ws_burger_house',
  name: 'Burger House Hyd',
  slug: 'burger-house-hyd',
  vertical: 'restaurant',
  city: 'Hyderabad',
  area: 'Latifabad Unit 7',
  address: 'Shop 14, Commercial Area, Latifabad Unit 7, Hyderabad',
  phone: '+92 300 1234567',
  whatsappPhone: '+92 300 1234567',
  whatsappConnected: true,
  currency: 'PKR',
  timezone: 'Asia/Karachi',
  prepTimeMinutes: 20,
  deliveryFee: 150,
  minOrder: 500,
};

export const useWorkspaceStore = create<WorkspaceState>((set) => ({
  currentWorkspace: defaultWorkspace,
  currentUser: defaultUser,
  onboardingDraft: {
    step: 1,
    businessType: 'restaurant',
    city: 'Hyderabad',
  },
  setWorkspace: (updates) =>
    set((state) => ({
      currentWorkspace: { ...state.currentWorkspace, ...updates },
    })),
  setUser: (updates) =>
    set((state) => ({
      currentUser: { ...state.currentUser, ...updates },
    })),
  clearAuth: () =>
    set(() => ({
      currentWorkspace: defaultWorkspace,
      currentUser: defaultUser,
    })),
  setVertical: (vertical) =>
    set((state) => {
      let workspaceUpdates: Partial<Workspace> = { vertical };
      if (vertical === 'salon') {
        workspaceUpdates = {
          ...workspaceUpdates,
          name: "King's Barber Studio",
          slug: 'kings-barber-studio',
          city: 'Hyderabad',
          area: 'Autobahn Road',
          address: 'Plot 4, Main Autobahn Road, Hyderabad, Sindh',
          phone: '+92 301 2345671',
          whatsappPhone: '+92 301 2345671',
        };
      } else if (vertical === 'restaurant') {
        workspaceUpdates = {
          ...workspaceUpdates,
          name: 'Burger House Hyd',
          slug: 'burger-house-hyd',
          city: 'Hyderabad',
          area: 'Latifabad Unit 7',
          address: 'Shop 14, Commercial Area, Latifabad Unit 7, Hyderabad',
          phone: '+92 300 1234567',
          whatsappPhone: '+92 300 1234567',
          deliveryFee: 150,
          currency: 'PKR',
          timezone: 'Asia/Karachi',
        };
      } else if (vertical === 'ecommerce') {
        workspaceUpdates = {
          ...workspaceUpdates,
          name: 'UrbanCart',
          slug: 'urbancart-hyd',
          city: 'Hyderabad',
          area: 'Qasimabad',
          address: 'Plot 12, Main Commercial Avenue, Qasimabad, Hyderabad, Sindh',
          phone: '+92 302 9876543',
          whatsappPhone: '+92 302 9876543',
          deliveryFee: 200,
          currency: 'PKR',
          timezone: 'Asia/Karachi',
        };
      } else if (vertical === 'clinic') {
        workspaceUpdates = {
          ...workspaceUpdates,
          name: 'Smile Dental',
          slug: 'smile-dental',
          city: 'Hyderabad',
          area: 'Qasimabad',
          address: 'Suite 3, Dental Plaza, Main Commercial Ave, Qasimabad, Hyderabad',
          phone: '+92 301 5551234',
          whatsappPhone: '+92 301 5551234',
        };
      } else if (vertical === 'agency') {
        workspaceUpdates = {
          ...workspaceUpdates,
          name: 'StudioFlow Agency',
          slug: 'studioflow-agency',
          city: 'Hyderabad',
          area: 'Autobahn Road',
          address: 'Floor 3, Tech Hub, Autobahn Road, Hyderabad, Sindh',
          phone: '+92 300 8765432',
          whatsappPhone: '+92 300 8765432',
          currency: 'PKR',
          timezone: 'Asia/Karachi',
        };
      } else if (vertical === 'other') {
        workspaceUpdates = {
          ...workspaceUpdates,
          name: 'PrimeFix Services',
          slug: 'primefix-services',
          city: 'Hyderabad',
          area: 'Latifabad',
          address: 'Shop 8, Commercial Center, Latifabad Unit 8, Hyderabad',
          phone: '+92 300 7654321',
          whatsappPhone: '+92 300 7654321',
          currency: 'PKR',
          timezone: 'Asia/Karachi',
        };
      }
      return {
        currentWorkspace: { ...state.currentWorkspace, ...workspaceUpdates },
      };
    }),
  updateOnboardingDraft: (draft) =>
    set((state) => ({
      onboardingDraft: { ...state.onboardingDraft, ...draft },
    })),
  resetOnboardingDraft: () =>
    set({
      onboardingDraft: { step: 1, businessType: 'restaurant', city: 'Hyderabad' },
    }),
}));
