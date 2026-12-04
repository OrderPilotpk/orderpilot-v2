import { create } from 'zustand';

interface UIState {
  /** The chat that is open on screen in the inbox ('' when none), so an alert about it is not shown on top of it. */
  openInboxChatId: string;
  setOpenInboxChatId: (id: string) => void;
  sidebarOpen: boolean;
  sidebarCollapsed: boolean;
  selectedOrderId: string | null;
  orderDetailOpen: boolean;
  selectedBookingId: string | null;
  bookingDetailOpen: boolean;
  selectedAppointmentId: string | null;
  appointmentDetailOpen: boolean;
  selectedInquiryId: string | null;
  inquiryDetailOpen: boolean;
  selectedCustomerId: string | null;
  customerDetailOpen: boolean;
  isQuickOrderModalOpen: boolean;
  isAddMenuItemModalOpen: boolean;
  isCSVImportModalOpen: boolean;
  isServiceModalOpen: boolean;
  isAddProductModalOpen: boolean;
  isProductCSVImportModalOpen: boolean;
  toggleSidebar: () => void;
  setSidebarOpen: (open: boolean) => void;
  toggleSidebarCollapsed: () => void;
  openOrderDetail: (orderId: string) => void;
  closeOrderDetail: () => void;
  openBookingDetail: (bookingId: string) => void;
  closeBookingDetail: () => void;
  openAppointmentDetail: (appointmentId: string) => void;
  closeAppointmentDetail: () => void;
  openInquiryDetail: (inquiryId: string) => void;
  closeInquiryDetail: () => void;
  openCustomerDetail: (customerId: string) => void;
  closeCustomerDetail: () => void;
  setQuickOrderModalOpen: (open: boolean) => void;
  setAddMenuItemModalOpen: (open: boolean) => void;
  setCSVImportModalOpen: (open: boolean) => void;
  setServiceModalOpen: (open: boolean) => void;
  setAddProductModalOpen: (open: boolean) => void;
  setProductCSVImportModalOpen: (open: boolean) => void;
}

function loadSidebarCollapsed(): boolean {
  try {
    return typeof window !== 'undefined' && window.localStorage?.getItem('orderpilot_sidebar_collapsed') === 'true';
  } catch {
    return false;
  }
}

export const useUIStore = create<UIState>((set) => ({
  openInboxChatId: '',
  setOpenInboxChatId: (id) => set({ openInboxChatId: id }),
  sidebarOpen: false,
  sidebarCollapsed: loadSidebarCollapsed(),
  selectedOrderId: null,
  orderDetailOpen: false,
  selectedBookingId: null,
  bookingDetailOpen: false,
  selectedAppointmentId: null,
  appointmentDetailOpen: false,
  selectedInquiryId: null,
  inquiryDetailOpen: false,
  selectedCustomerId: null,
  customerDetailOpen: false,
  isQuickOrderModalOpen: false,
  isAddMenuItemModalOpen: false,
  isCSVImportModalOpen: false,
  isServiceModalOpen: false,
  isAddProductModalOpen: false,
  isProductCSVImportModalOpen: false,
  toggleSidebar: () => set((state) => ({ sidebarOpen: !state.sidebarOpen })),
  setSidebarOpen: (open) => set({ sidebarOpen: open }),
  toggleSidebarCollapsed: () =>
    set((state) => {
      const next = !state.sidebarCollapsed;
      try {
        window.localStorage?.setItem('orderpilot_sidebar_collapsed', next ? 'true' : 'false');
      } catch {
        // ignore storage errors
      }
      return { sidebarCollapsed: next };
    }),
  openOrderDetail: (orderId) => set({ selectedOrderId: orderId, orderDetailOpen: true }),
  closeOrderDetail: () => set({ orderDetailOpen: false, selectedOrderId: null }),
  openBookingDetail: (bookingId) => set({ selectedBookingId: bookingId, bookingDetailOpen: true }),
  closeBookingDetail: () => set({ bookingDetailOpen: false, selectedBookingId: null }),
  openAppointmentDetail: (appointmentId) =>
    set({ selectedAppointmentId: appointmentId, appointmentDetailOpen: true }),
  closeAppointmentDetail: () =>
    set({ appointmentDetailOpen: false, selectedAppointmentId: null }),
  openInquiryDetail: (inquiryId) =>
    set({ selectedInquiryId: inquiryId, inquiryDetailOpen: true }),
  closeInquiryDetail: () =>
    set({ inquiryDetailOpen: false, selectedInquiryId: null }),
  openCustomerDetail: (customerId) => set({ selectedCustomerId: customerId, customerDetailOpen: true }),
  closeCustomerDetail: () => set({ customerDetailOpen: false, selectedCustomerId: null }),
  setQuickOrderModalOpen: (open) => set({ isQuickOrderModalOpen: open }),
  setAddMenuItemModalOpen: (open) => set({ isAddMenuItemModalOpen: open }),
  setCSVImportModalOpen: (open) => set({ isCSVImportModalOpen: open }),
  setServiceModalOpen: (open) => set({ isServiceModalOpen: open }),
  setAddProductModalOpen: (open) => set({ isAddProductModalOpen: open }),
  setProductCSVImportModalOpen: (open) => set({ isProductCSVImportModalOpen: open }),
}));

