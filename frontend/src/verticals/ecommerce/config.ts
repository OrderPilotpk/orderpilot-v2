import { VerticalConfig } from '../types';

export const ecommerceConfig: VerticalConfig = {
  id: 'ecommerce',
  name: 'Ecommerce & Retail',
  description: 'Physical products, delivery tracking & catalog sales',
  badge: 'Ecommerce Mode',
  capabilities: [
    'orders',
    'products',
    'customers',
    'inbox',
    'broadcast',
    'knowledge',
    'analytics',
  ],
  terminology: {
    operationsLabel: 'Orders',
    operationsSingular: 'Order',
    catalogLabel: 'Products',
    catalogSingular: 'Product',
    unitTerm: 'Items',
    currencyPrefix: 'PKR',
  },
  navItems: [
    { label: 'Overview', href: '/dashboard', icon: 'LayoutDashboard', section: 'operations' },
    { label: 'Orders', href: '/orders', icon: 'Package', badge: 'Live', section: 'operations' },
    { label: 'Products', href: '/products', icon: 'ShoppingBag', section: 'operations' },
    { label: 'Customers', href: '/customers', icon: 'Users', section: 'customers' },
    { label: 'WhatsApp', href: '/inbox', icon: 'MessageSquare', badge: 'Active', section: 'customers' },
    { label: 'Broadcast', href: '/broadcast', icon: 'Megaphone', section: 'growth' },
    { label: 'Analytics', href: '/analytics', icon: 'BarChart3', section: 'growth' },
    { label: 'Knowledge', href: '/knowledge', icon: 'Brain', section: 'ai' },
    { label: 'Settings', href: '/settings', icon: 'Settings', section: 'system' },
  ],
  quickActions: [
    { label: 'New Order', action: 'create_order', icon: 'Plus' },
    { label: 'Add Product', action: 'add_product', icon: 'Plus' },
    { label: 'Send Broadcast', action: 'send_broadcast', icon: 'Send' },
  ],
};
