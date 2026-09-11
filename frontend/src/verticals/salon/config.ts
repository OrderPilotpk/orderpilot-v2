import { VerticalConfig } from '../types';

export const salonConfig: VerticalConfig = {
  id: 'salon',
  name: 'Barber & Salon',
  description: 'Haircuts, styling, grooming appointments & treatments',
  badge: 'Salon Mode',
  capabilities: [
    'bookings',
    'services',
    'customers',
    'inbox',
    'broadcast',
    'knowledge',
    'analytics',
  ],
  terminology: {
    operationsLabel: 'Bookings',
    operationsSingular: 'Booking',
    catalogLabel: 'Services',
    catalogSingular: 'Service',
    unitTerm: 'Slots',
    currencyPrefix: 'PKR',
  },
  navItems: [
    { label: 'Overview', href: '/dashboard', icon: 'LayoutDashboard', section: 'operations' },
    { label: 'Bookings', href: '/bookings', icon: 'CalendarDays', badge: 'Live', section: 'operations' },
    { label: 'Services', href: '/services', icon: 'Scissors', section: 'operations' },
    { label: 'Customers', href: '/customers', icon: 'Users', section: 'customers' },
    { label: 'WhatsApp', href: '/inbox', icon: 'MessageSquare', badge: 'Active', section: 'customers' },
    { label: 'Broadcast', href: '/broadcast', icon: 'Megaphone', section: 'growth' },
    { label: 'Analytics', href: '/analytics', icon: 'BarChart3', section: 'growth' },
    { label: 'Knowledge', href: '/knowledge', icon: 'Brain', section: 'ai' },
    { label: 'Settings', href: '/settings', icon: 'Settings', section: 'system' },
  ],
  quickActions: [
    { label: 'New Booking', action: 'create_booking', icon: 'Plus' },
    { label: 'Add Service', action: 'add_service', icon: 'Scissors' },
  ],
};
