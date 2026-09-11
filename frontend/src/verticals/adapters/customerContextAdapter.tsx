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
    primary: customer.area,
    secondary: customer.address,
  }),
  renderDrawerContext: () => null,
  renderInboxContext: ({ customer, conversation, openOrderDetail }) => (
    <>
      {/* Location info */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Delivery Location
        </span>
        <p className="font-semibold text-brand-navy">{customer.area}</p>
        <p className="text-brand-muted leading-relaxed">{customer.address}</p>
      </div>

      {/* Active Order Card */}
      {conversation?.recentOrderNumber && (
        <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
          <div className="flex items-center justify-between">
            <span className="font-bold text-brand-navy flex items-center gap-1">
              <ShoppingBag className="w-3.5 h-3.5 text-brand-primary" />
              Live Order {conversation.recentOrderNumber}
            </span>
            <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
              In Kitchen
            </span>
          </div>
          <p className="text-brand-muted text-[11px]">
            2x Smash Beef Burger, 1x Loaded Fries
          </p>
          <Button
            size="sm"
            variant="outline"
            onClick={() => openOrderDetail('ord_101')}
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
    primary: customer.area,
  }),
  renderDrawerContext: () => (
    <div className="grid grid-cols-2 gap-3">
      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <UserCheck className="w-3 h-3 text-brand-primary" />
          Preferred Barber
        </span>
        <p className="font-bold text-xs text-brand-navy">Kashif Ali</p>
        <span className="text-[10px] text-brand-muted">Senior Stylist</span>
      </div>

      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <Scissors className="w-3 h-3 text-brand-primary" />
          Last Service
        </span>
        <p className="font-bold text-xs text-brand-navy truncate">King's Signature Combo</p>
        <span className="text-[10px] text-brand-muted">45 mins • PKR 850</span>
      </div>
    </div>
  ),
  renderInboxContext: ({ customer, openBookingDetail }) => (
    <>
      <div className="p-3 rounded-xl border border-brand-border bg-white space-y-2 text-xs">
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <Scissors className="w-3.5 h-3.5 text-brand-primary" />
            Last Service:
          </span>
          <span className="font-bold text-brand-navy">King's Signature Combo</span>
        </div>
        <div className="flex items-center justify-between">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <User className="w-3.5 h-3.5 text-brand-primary" />
            Preferred Staff:
          </span>
          <span className="font-bold text-brand-navy">Kashif Ali</span>
        </div>
      </div>

      {/* Location info */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Client Neighborhood
        </span>
        <p className="font-semibold text-brand-navy">{customer.area}</p>
      </div>

      {/* Upcoming Booking Card */}
      <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
        <div className="flex items-center justify-between">
          <span className="font-bold text-brand-navy flex items-center gap-1">
            <CalendarDays className="w-3.5 h-3.5 text-brand-primary" />
            Upcoming Booking #BK-8024
          </span>
          <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
            Confirmed
          </span>
        </div>
        <p className="text-brand-muted text-[11px]">
          Tomorrow at 02:00 PM • Kashif Ali (45 mins)
        </p>
        <Button
          size="sm"
          variant="outline"
          onClick={() => openBookingDetail('bk_101')}
          className="w-full text-xs h-8 bg-white"
        >
          View Booking Details
        </Button>
      </div>
    </>
  ),
};

// 3. Ecommerce Adapter
export const ecommerceCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Shipping & Delivery Address',
  notesPlaceholder:
    "Add internal notes regarding customer delivery preferences, package handling, or sizing notes...",
  getLocation: (customer) => ({
    label: 'Shipping Address',
    primary: `${customer.area}, Hyderabad`,
    secondary: customer.address,
  }),
  renderDrawerContext: () => (
    <div className="grid grid-cols-2 gap-3">
      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <ShoppingBag className="w-3 h-3 text-brand-primary" />
          Last Product
        </span>
        <p className="font-bold text-xs text-brand-navy truncate">Heavyweight Hoodie</p>
        <span className="text-[10px] text-brand-muted">Jet Black (Size L)</span>
      </div>

      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <Clock className="w-3 h-3 text-brand-primary" />
          Fulfillment
        </span>
        <p className="font-bold text-xs text-brand-navy">Cash on Delivery</p>
        <span className="text-[10px] text-brand-muted">Doorstep Delivery</span>
      </div>
    </div>
  ),
  renderInboxContext: ({ customer, openOrderDetail }) => (
    <>
      <div className="p-3 rounded-xl border border-brand-border bg-white space-y-2 text-xs">
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <ShoppingBag className="w-3.5 h-3.5 text-brand-primary" />
            Last Product:
          </span>
          <span className="font-bold text-brand-navy truncate max-w-[150px]">
            Oversized Hoodie (L)
          </span>
        </div>
        <div className="flex items-center justify-between">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <CreditCard className="w-3.5 h-3.5 text-brand-primary" />
            Payment Pref:
          </span>
          <span className="font-bold text-brand-navy">Cash on Delivery</span>
        </div>
      </div>

      {/* Delivery Address */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Shipping Address
        </span>
        <p className="font-semibold text-brand-navy">{customer.area}, Hyderabad</p>
        <p className="text-brand-muted leading-relaxed">{customer.address}</p>
      </div>

      {/* Active Ecommerce Order Card */}
      <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
        <div className="flex items-center justify-between">
          <span className="font-bold text-brand-navy flex items-center gap-1">
            <ShoppingBag className="w-3.5 h-3.5 text-brand-primary" />
            Live Order #ORD-EC-1042
          </span>
          <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-blue-100 text-blue-800">
            New Order
          </span>
        </div>
        <p className="text-brand-muted text-[11px]">
          1x Heavyweight Fleece Hoodie (Jet Black / L) • PKR 3,690
        </p>
        <Button
          size="sm"
          variant="outline"
          onClick={() => openOrderDetail('ord_ec_101')}
          className="w-full text-xs h-8 bg-white"
        >
          View Order Details
        </Button>
      </div>
    </>
  ),
};

// 4. Clinic Adapter
export const clinicCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Patient Neighborhood & Area',
  notesPlaceholder:
    'Add operational scheduling notes (e.g. prefers evening appointments, requested reminder before visit, accompanied by family)...',
  getLocation: (customer) => ({
    label: 'Patient Area',
    primary: customer.area,
  }),
  renderDrawerContext: () => (
    <div className="grid grid-cols-2 gap-3">
      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <UserCheck className="w-3 h-3 text-brand-primary" />
          Consulting Doctor
        </span>
        <p className="font-bold text-xs text-brand-navy">Dr. Ahmed Raza</p>
        <span className="text-[10px] text-brand-muted">Lead Dental Surgeon</span>
      </div>

      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <Sparkles className="w-3 h-3 text-brand-primary" />
          Last Service
        </span>
        <p className="font-bold text-xs text-brand-navy truncate">Teeth Cleaning</p>
        <span className="text-[10px] text-brand-muted">45 mins • PKR 3,500</span>
      </div>
    </div>
  ),
  renderInboxContext: ({ customer, openAppointmentDetail }) => (
    <>
      <div className="p-3 rounded-xl border border-brand-border bg-white space-y-2 text-xs">
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <Sparkles className="w-3.5 h-3.5 text-brand-primary" />
            Last Service:
          </span>
          <span className="font-bold text-brand-navy">Teeth Cleaning</span>
        </div>
        <div className="flex items-center justify-between">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <User className="w-3.5 h-3.5 text-brand-primary" />
            Doctor:
          </span>
          <span className="font-bold text-brand-navy">Dr. Ahmed Raza</span>
        </div>
      </div>

      {/* Location info */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Patient Area
        </span>
        <p className="font-semibold text-brand-navy">{customer.area}</p>
      </div>

      {/* Upcoming Appointment Card */}
      <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
        <div className="flex items-center justify-between">
          <span className="font-bold text-brand-navy flex items-center gap-1">
            <CalendarDays className="w-3.5 h-3.5 text-brand-primary" />
            Appointment #APT-301
          </span>
          <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
            Confirmed
          </span>
        </div>
        <p className="text-brand-muted text-[11px]">
          Today at 04:30 PM • Dr. Ahmed Raza (30 mins)
        </p>
        <Button
          size="sm"
          variant="outline"
          onClick={() => openAppointmentDetail?.('apt_301')}
          className="w-full text-xs h-8 bg-white"
        >
          View Appointment Details
        </Button>
      </div>
    </>
  ),
};

// 5. Agency Adapter
export const agencyCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Office / Business Location',
  notesPlaceholder:
    'Add operational client requirements, meeting preferences, or project scope notes...',
  getLocation: (customer) => ({
    label: 'Client Location',
    primary: customer.area,
    secondary: customer.address,
  }),
  renderDrawerContext: () => (
    <div className="grid grid-cols-2 gap-3">
      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <Briefcase className="w-3 h-3 text-brand-primary" />
          Requested Service
        </span>
        <p className="font-bold text-xs text-brand-navy truncate">Website Development</p>
        <span className="text-[10px] text-brand-muted">5-page business site</span>
      </div>

      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <FileText className="w-3 h-3 text-brand-primary" />
          Inquiry Status
        </span>
        <p className="font-bold text-xs text-emerald-700">Qualified</p>
        <span className="text-[10px] text-brand-muted">Ready for scope review</span>
      </div>
    </div>
  ),
  renderInboxContext: ({ customer, openInquiryDetail }) => (
    <>
      <div className="p-3 rounded-xl border border-brand-border bg-white space-y-2 text-xs">
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <Briefcase className="w-3.5 h-3.5 text-brand-primary" />
            Requested Service:
          </span>
          <span className="font-bold text-brand-navy">Website Development</span>
        </div>
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <FileText className="w-3.5 h-3.5 text-brand-primary" />
            Inquiry Status:
          </span>
          <span className="font-bold text-emerald-600">Qualified</span>
        </div>
        <div className="flex items-center justify-between">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <Clock className="w-3.5 h-3.5 text-brand-primary" />
            Last Contact:
          </span>
          <span className="font-bold text-brand-navy">12 min ago</span>
        </div>
      </div>

      {/* Location info */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Client Location
        </span>
        <p className="font-semibold text-brand-navy">{customer.area}</p>
        {customer.address && <p className="text-brand-muted text-[11px]">{customer.address}</p>}
      </div>

      {/* Active Inquiry Card */}
      <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
        <div className="flex items-center justify-between">
          <span className="font-bold text-brand-navy flex items-center gap-1">
            <FileText className="w-3.5 h-3.5 text-brand-primary" />
            Active Inquiry #INQ-201
          </span>
          <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800">
            Qualified
          </span>
        </div>
        <p className="text-brand-muted text-[11px]">
          Website Development • 5-page real estate portal
        </p>
        <Button
          size="sm"
          variant="outline"
          onClick={() => openInquiryDetail?.('inq_501')}
          className="w-full text-xs h-8 bg-white"
        >
          View Inquiry Details
        </Button>
      </div>
    </>
  ),
};

// 6. Generic "Other" Adapter
export const otherCustomerAdapter: CustomerContextAdapter = {
  locationLabel: 'Customer Area & Address',
  notesPlaceholder:
    'Add operational customer notes, visit timings, or service preferences...',
  getLocation: (customer) => ({
    label: 'Customer Location',
    primary: customer.area,
    secondary: customer.address,
  }),
  renderDrawerContext: () => (
    <div className="grid grid-cols-2 gap-3">
      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <Briefcase className="w-3 h-3 text-brand-primary" />
          Requested Service
        </span>
        <p className="font-bold text-xs text-brand-navy truncate">AC Repair & Servicing</p>
        <span className="text-[10px] text-brand-muted">Split AC diagnostic</span>
      </div>

      <div className="p-3.5 rounded-xl border border-brand-border bg-brand-bg/40 space-y-1">
        <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
          <FileText className="w-3 h-3 text-brand-primary" />
          Inquiry Status
        </span>
        <p className="font-bold text-xs text-blue-700">New</p>
        <span className="text-[10px] text-brand-muted">Awaiting scheduling</span>
      </div>
    </div>
  ),
  renderInboxContext: ({ customer, openInquiryDetail }) => (
    <>
      <div className="p-3 rounded-xl border border-brand-border bg-white space-y-2 text-xs">
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <Briefcase className="w-3.5 h-3.5 text-brand-primary" />
            Requested Service:
          </span>
          <span className="font-bold text-brand-navy">AC Repair & Servicing</span>
        </div>
        <div className="flex items-center justify-between pb-1.5 border-b border-brand-border/60">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <FileText className="w-3.5 h-3.5 text-brand-primary" />
            Inquiry Status:
          </span>
          <span className="font-bold text-blue-600">New</span>
        </div>
        <div className="flex items-center justify-between">
          <span className="text-brand-muted flex items-center gap-1 font-semibold text-[11px]">
            <Clock className="w-3.5 h-3.5 text-brand-primary" />
            Last Contact:
          </span>
          <span className="font-bold text-brand-navy">5 min ago</span>
        </div>
      </div>

      {/* Location info */}
      <div className="p-3 rounded-xl border border-brand-border space-y-1 text-xs">
        <span className="font-bold text-brand-muted uppercase text-[10px] flex items-center gap-1">
          <MapPin className="w-3 h-3 text-brand-primary" />
          Customer Location
        </span>
        <p className="font-semibold text-brand-navy">{customer.area}</p>
        {customer.address && <p className="text-brand-muted text-[11px]">{customer.address}</p>}
      </div>

      {/* Active Inquiry Card */}
      <div className="p-3 rounded-xl border border-brand-primary/40 bg-brand-primary-light/20 space-y-2 text-xs">
        <div className="flex items-center justify-between">
          <span className="font-bold text-brand-navy flex items-center gap-1">
            <FileText className="w-3.5 h-3.5 text-brand-primary" />
            Active Request #INQ-OT-1
          </span>
          <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-blue-100 text-blue-800">
            New
          </span>
        </div>
        <p className="text-brand-muted text-[11px]">
          AC Repair & Servicing • Split AC cooling fault
        </p>
        <Button
          size="sm"
          variant="outline"
          onClick={() => openInquiryDetail?.('inq_ot_1')}
          className="w-full text-xs h-8 bg-white"
        >
          View Inquiry Details
        </Button>
      </div>
    </>
  ),
};

// Adapter Registry Resolver
const adapterRegistry: Partial<Record<BusinessVertical, CustomerContextAdapter>> = {
  restaurant: restaurantCustomerAdapter,
  salon: salonCustomerAdapter,
  ecommerce: ecommerceCustomerAdapter,
  clinic: clinicCustomerAdapter,
  agency: agencyCustomerAdapter,
  other: otherCustomerAdapter,
};

export function getCustomerContextAdapter(vertical: BusinessVertical): CustomerContextAdapter {
  return adapterRegistry[vertical] || restaurantCustomerAdapter;
}

