import { VerticalConfig } from '../types';

export const otherConfig: VerticalConfig = {
  id: 'other',
  name: 'General Services',
  description: 'Inquiries, specialized services & customer request intake',
  badge: 'Service Mode',
  capabilities: [
    'inquiries',
    'services',
    'customers',
    'inbox',
    'broadcast',
    'knowledge',
    'analytics',
  ],
  terminology: {
    operationsLabel: 'Inquiries',
    operationsSingular: 'Inquiry',
    catalogLabel: 'Services',
    catalogSingular: 'Service',
    unitTerm: 'Inquiries',
    currencyPrefix: 'PKR',
  },
  navItems: [
    { label: 'Overview', href: '/dashboard', icon: 'LayoutDashboard', section: 'operations' },
    { label: 'Inquiries', href: '/inquiries', icon: 'FileText', badge: 'Live', section: 'operations' },
    { label: 'Services', href: '/services', icon: 'Wrench', section: 'operations' },
    { label: 'Customers', href: '/customers', icon: 'Users', section: 'customers' },
    { label: 'WhatsApp', href: '/inbox', icon: 'MessageSquare', badge: 'Active', section: 'customers' },
    { label: 'Broadcast', href: '/broadcast', icon: 'Megaphone', section: 'growth' },
    { label: 'Analytics', href: '/analytics', icon: 'BarChart3', section: 'growth' },
    { label: 'Knowledge', href: '/knowledge', icon: 'Brain', section: 'ai' },
    { label: 'Settings', href: '/settings', icon: 'Settings', section: 'system' },
  ],
  quickActions: [
    { label: 'New Inquiry', action: 'create_inquiry', icon: 'Plus' },
    { label: 'Add Service', action: 'add_service', icon: 'Wrench' },
  ],
};
