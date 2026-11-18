import { LucideIcon } from 'lucide-react';
import { BusinessVertical } from '../types';

export interface NavItemConfig {
  label: string;
  href: string;
  icon: string; // Lucide icon identifier
  badge?: string;
  section?: 'operations' | 'customers' | 'growth' | 'ai' | 'system';
  /** When set, only users with one of these workspace roles see the entry (the route enforces it too). */
  roles?: string[];
}

export interface VerticalTerminology {
  operationsLabel: string; // e.g. "Orders", "Bookings", "Appointments", "Inquiries"
  operationsSingular: string; // "Order", "Booking", "Appointment"
  catalogLabel: string; // "Menu", "Services", "Products"
  catalogSingular: string; // "Menu Item", "Service", "Product"
  unitTerm: string; // "Items", "Seats", "Items"
  currencyPrefix: string; // "PKR"
}

export type Capability =
  | 'orders'
  | 'bookings'
  | 'appointments'
  | 'inquiries'
  | 'menu'
  | 'products'
  | 'services'
  | 'customers'
  | 'inbox'
  | 'broadcast'
  | 'knowledge'
  | 'analytics';

export interface VerticalConfig {
  id: BusinessVertical;
  name: string;
  description: string;
  badge: string;
  capabilities: Capability[];
  terminology: VerticalTerminology;
  navItems: NavItemConfig[];
  quickActions: {
    label: string;
    action: string;
    icon: string;
  }[];
}

