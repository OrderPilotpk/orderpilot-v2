import { VerticalConfig } from '../types';

export const restaurantConfig: VerticalConfig = {
  id: 'restaurant',
  name: 'Restaurant',
  description: 'Food & beverage, dining, takeaways, and doorstep delivery',
  badge: 'Restaurant Mode',
  capabilities: [
    'orders',
    'menu',
    'customers',
    'inbox',
    'broadcast',
    'knowledge',
    'analytics',
  ],
  terminology: {
    operationsLabel: 'Orders',
    operationsSingular: 'Order',
    catalogLabel: 'Menu',
    catalogSingular: 'Menu Item',
    unitTerm: 'Items',
    currencyPrefix: 'PKR',
  },
  navItems: [
    {
      label: 'Overview',
      href: '/dashboard',
      icon: 'LayoutDashboard',
      section: 'operations',
    },
    {
      label: 'Orders',
      href: '/orders',
      icon: 'ShoppingBag',
      badge: 'Live',
      section: 'operations',
    },
    {
      label: 'Kitchen',
      href: '/kitchen',
      icon: 'ChefHat',
      section: 'operations',
    },
    {
      label: 'Menu',
      href: '/menu',
      icon: 'UtensilsCrossed',
      section: 'operations',
    },
    {
      label: 'Table Ordering',
      href: '/tables',
      icon: 'QrCode',
      section: 'operations',
    },
    {
      label: 'Customers',
      href: '/customers',
      icon: 'Users',
      section: 'customers',
    },
    {
      label: 'WhatsApp',
      href: '/inbox',
      icon: 'MessageSquare',
      badge: 'Active',
      section: 'customers',
    },
    {
      label: 'Broadcast',
      href: '/broadcast',
      icon: 'Megaphone',
      section: 'growth',
    },
    {
      label: 'Analytics',
      href: '/analytics',
      icon: 'BarChart3',
      section: 'growth',
    },
    {
      label: 'Knowledge',
      href: '/knowledge',
      icon: 'Brain',
      section: 'ai',
    },
    {
      label: 'Wallet & Billing',
      href: '/billing',
      icon: 'Wallet',
      section: 'system',
      roles: ['owner', 'manager'],
    },
    {
      label: 'Settings',
      href: '/settings',
      icon: 'Settings',
      section: 'system',
    },
  ],
  quickActions: [
    {
      label: 'New Order',
      action: 'create_order',
      icon: 'Plus',
    },
    {
      label: 'Add Menu Item',
      action: 'add_menu_item',
      icon: 'Utensils',
    },
    {
      label: 'Send Broadcast',
      action: 'send_broadcast',
      icon: 'Send',
    },
  ],
};
