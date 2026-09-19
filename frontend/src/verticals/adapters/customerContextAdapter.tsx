import React from 'react';
import { Customer, Conversation, BusinessVertical } from '../../types';
import {
  Scissors,
  User,
  MapPin,
  CalendarDays,
  ShoppingBag,
  CreditCard,
  UserCheck,
  Clock,
  Sparkles,
  Briefcase,
  FileText,
} from 'lucide-react';
import { Button } from '../../components/ui/button';

export interface CustomerContextLocation {
  label: string;
  primary: string;
  secondary?: string;
}

export interface CustomerContextRenderProps {
  customer: Customer;
  conversation?: Conversation;
  openOrderDetail: (id: string) => void;
  openBookingDetail: (id: string) => void;
  openAppointmentDetail?: (id: string) => void;
  openInquiryDetail?: (id: string) => void;
}

export interface CustomerContextAdapter {
  locationLabel: string;
  notesPlaceholder: string;
  getLocation: (customer: Customer) => CustomerContextLocation;
  renderInboxContext: (props: CustomerContextRenderProps) => React.ReactNode;
  renderDrawerContext?: (customer: Customer) => React.ReactNode;
}

// 1. Restaurant Adapter
export const restaurantCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Primary Delivery Location',
  notesPlaceholder:
    "Add internal notes about this customer's tastes, family size, or special instructions...",
  getLocation: (customer) => ({
    label: 'Delivery Location',
    primary: customer.area || 'No area specified',
    secondary: customer.address || '',
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer, conversation, openOrderDetail }) => (
    <>
      {/* Location info */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs bg-white">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Delivery Location
        </span>
        <p className="font-semibold text-brand-navy">{customer.area || 'Not provided'}</p>
        {customer.address && (
          <p className="text-brand-muted leading-relaxed">{customer.address}</p>
        )}
      </div>

      {/* Active Order Card */}
      {conversation?.recentOrderNumber && (
        <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
          <div className="flex items-center justify-between">
            <span className="font-bold text-brand-navy flex items-center gap-1">
              <ShoppingBag className="w-3.5 h-3.5 text-brand-primary" />
              Order {conversation.recentOrderNumber}
            </span>
            <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
              Active Order
            </span>
          </div>
          <Button
            size="sm"
            variant="outline"
            onClick={() => openOrderDetail(conversation.recentOrderNumber || '')}
            className="w-full text-xs h-8 bg-white"
          >
            View Order Details
          </Button>
        </div>
      )}
    </>
  ),
};

// 2. Salon Adapter
export const salonCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Client Neighborhood & Area',
  notesPlaceholder:
    'Add styling preferences (e.g. low fade, razor lineup, beard oil preference)...',
  getLocation: (customer) => ({
    label: 'Client Neighborhood',
    primary: customer.area || 'No neighborhood specified',
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer }) => (
    <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs bg-white">
      <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
        <MapPin className="w-3 h-3 text-brand-primary" />
        Client Neighborhood
      </span>
      <p className="font-semibold text-brand-navy">{customer.area || 'Not provided'}</p>
    </div>
  ),
};

// 3. Ecommerce Adapter
export const ecommerceCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Shipping & Delivery Address',
  notesPlaceholder:
    "Add internal notes regarding customer delivery preferences, package handling, or sizing notes...",
  getLocation: (customer) => ({
    label: 'Shipping Address',
    primary: customer.area || 'No area specified',
    secondary: customer.address || '',
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer }) => (
    <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs bg-white">
      <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
        <MapPin className="w-3 h-3 text-brand-primary" />
        Shipping Address
      </span>
      <p className="font-semibold text-brand-navy">{customer.area || 'Not provided'}</p>
      {customer.address && (
        <p className="text-brand-muted leading-relaxed">{customer.address}</p>
      )}
    </div>
  ),
};

// 4. Clinic Adapter
export const clinicCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Patient Neighborhood & Area',
  notesPlaceholder:
    'Add operational scheduling notes (e.g. prefers evening appointments, requested reminder before visit, accompanied by family)...',
  getLocation: (customer) => ({
    label: 'Patient Area',
    primary: customer.area || 'No area specified',
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer }) => (
    <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs bg-white">
      <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
        <MapPin className="w-3 h-3 text-brand-primary" />
        Patient Area
      </span>
      <p className="font-semibold text-brand-navy">{customer.area || 'Not provided'}</p>
    </div>
  ),
};

// 5. Agency Adapter
export const agencyCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Client Location & Organization',
  notesPlaceholder:
    'Add business requirements, budget range, preferred tech stack, decision makers...',
  getLocation: (customer) => ({
    label: 'Client Location',
    primary: customer.area || 'No location specified',
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer }) => (
    <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs bg-white">
      <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
        <MapPin className="w-3 h-3 text-brand-primary" />
        Client Location
      </span>
      <p className="font-semibold text-brand-navy">{customer.area || 'Not provided'}</p>
    </div>
  ),
};

// 6. Other / Home Services Adapter
export const otherCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Service Location & Address',
  notesPlaceholder:
    'Add appliance brand, model details, recurring issues, gate code or technician access instructions...',
  getLocation: (customer) => ({
    label: 'Service Location',
    primary: customer.area || 'No area specified',
    secondary: customer.address || '',
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer }) => (
    <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs bg-white">
      <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
        <MapPin className="w-3 h-3 text-brand-primary" />
        Service Location
      </span>
      <p className="font-semibold text-brand-navy">{customer.area || 'Not provided'}</p>
      {customer.address && (
        <p className="text-brand-muted leading-relaxed">{customer.address}</p>
      )}
    </div>
  ),
};

// Adapter registry lookup
export const getCustomerContextAdapter = (
  vertical: BusinessVertical
): CustomerContextAdapter => {
  switch (vertical) {
    case 'restaurant':
      return restaurantCustomerAdapter;
    case 'salon':
      return salonCustomerAdapter;
    case 'ecommerce':
      return ecommerceCustomerAdapter;
    case 'clinic':
      return clinicCustomerAdapter;
    case 'agency':
      return agencyCustomerAdapter;
    case 'other':
    default:
      return otherCustomerAdapter;
  }
};
