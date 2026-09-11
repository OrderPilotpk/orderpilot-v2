import { VerticalConfig } from '../types';

export const clinicConfig: VerticalConfig = {
  id: 'clinic',
  name: 'Clinic & Dental',
  description: 'Appointments, patient consultations & dental treatments',
  badge: 'Clinic Mode',
  capabilities: [
    'appointments',
    'services',
    'customers',
    'inbox',
    'broadcast',
    'knowledge',
    'analytics',
  ],
  terminology: {
    operationsLabel: 'Appointments',
    operationsSingular: 'Appointment',
    catalogLabel: 'Services',
    catalogSingular: 'Service',
    unitTerm: 'Slots',
    currencyPrefix: 'PKR',
  },
  navItems: [
    { label: 'Overview', href: '/dashboard', icon: 'LayoutDashboard', section: 'operations' },
    { label: 'Appointments', href: '/appointments', icon: 'CalendarDays', badge: 'Live', section: 'operations' },
    { label: 'Services', href: '/services', icon: 'Sparkles', section: 'operations' },
    { label: 'Customers', href: '/customers', icon: 'Users', section: 'customers' },
    { label: 'WhatsApp', href: '/inbox', icon: 'MessageSquare', badge: 'Active', section: 'customers' },
    { label: 'Broadcast', href: '/broadcast', icon: 'Megaphone', section: 'growth' },
    { label: 'Analytics', href: '/analytics', icon: 'BarChart3', section: 'growth' },
    { label: 'Knowledge', href: '/knowledge', icon: 'Brain', section: 'ai' },
    { label: 'Settings', href: '/settings', icon: 'Settings', section: 'system' },
  ],
  quickActions: [
    { label: 'New Appointment', action: 'create_appointment', icon: 'Plus' },
    { label: 'Add Service', action: 'add_service', icon: 'Sparkles' },
  ],
};
