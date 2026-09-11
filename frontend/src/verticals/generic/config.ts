import { VerticalConfig } from '../types';
import { BusinessVertical } from '../../types';

export function createGenericConfig(
  id: BusinessVertical,
  name: string,
  badge: string,
  opsLabel: string,
  opsSingular: string,
  catLabel: string,
  catSingular: string,
  iconName: string
): VerticalConfig {
  return {
    id,
    name,
    description: `Lightweight operational dashboard for ${name}`,
    badge,
    capabilities: [
      'customers',
      'inbox',
      'broadcast',
      'knowledge',
      'analytics',
    ],
    terminology: {
      operationsLabel: opsLabel,
      operationsSingular: opsSingular,
      catalogLabel: catLabel,
      catalogSingular: catSingular,
      unitTerm: 'Slots',
      currencyPrefix: 'PKR',
    },
    navItems: [
      { label: 'Overview', href: '/dashboard', icon: 'LayoutDashboard', section: 'operations' },
      { label: opsLabel, href: '/orders', icon: iconName, badge: 'Live', section: 'operations' },
      { label: catLabel, href: '/menu', icon: 'Briefcase', section: 'operations' },
      { label: 'Customers', href: '/customers', icon: 'Users', section: 'customers' },
      { label: 'WhatsApp', href: '/inbox', icon: 'MessageSquare', badge: 'Active', section: 'customers' },
      { label: 'Broadcast', href: '/broadcast', icon: 'Megaphone', section: 'growth' },
      { label: 'Analytics', href: '/analytics', icon: 'BarChart3', section: 'growth' },
      { label: 'Knowledge', href: '/knowledge', icon: 'Brain', section: 'ai' },
      { label: 'Settings', href: '/settings', icon: 'Settings', section: 'system' },
    ],
    quickActions: [
      { label: `New ${opsSingular}`, action: 'create_op', icon: 'Plus' },
      { label: `Add ${catSingular}`, action: 'add_service', icon: 'PlusCircle' },
    ],
  };
}

export const clinicConfig = createGenericConfig(
  'clinic',
  'Medical Clinic',
  'Clinic Mode',
  'Appointments',
  'Appointment',
  'Services',
  'Consultation',
  'Stethoscope'
);

export const agencyConfig = createGenericConfig(
  'agency',
  'Agency & Services',
  'Agency Mode',
  'Inquiries',
  'Inquiry',
  'Packages',
  'Service Package',
  'HelpCircle'
);

export const otherConfig = createGenericConfig(
  'other',
  'General Business',
  'Standard Mode',
  'Requests',
  'Request',
  'Services',
  'Offering',
  'Layers'
);
