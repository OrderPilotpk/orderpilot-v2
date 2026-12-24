import {
  LayoutDashboard,
  ShoppingBag,
  UtensilsCrossed,
  Users,
  MessageSquare,
  Megaphone,
  BarChart3,
  Brain,
  Settings,
  Wallet,
  CalendarDays,
  Scissors,
  Package,
  Tag,
  ChefHat,
  QrCode,
  Globe,
} from 'lucide-react';
import type { NavItemConfig, VerticalConfig } from '../../verticals/types';

export const navIconMap: Record<string, any> = {
  LayoutDashboard,
  ShoppingBag,
  UtensilsCrossed,
  ChefHat,
  Users,
  MessageSquare,
  Megaphone,
  BarChart3,
  Brain,
  Settings,
  Wallet,
  CalendarDays,
  Scissors,
  Package,
  Tag,
  QrCode,
  Globe,
};

export const FALLBACK_PAGE_TITLES: Record<string, string> = {
  '/orders': 'Orders',
  '/kitchen': 'Kitchen',
  '/menu': 'Menu',
  '/tables': 'Table & QR',
  '/website': 'Website',
  '/products': 'Products',
  '/bookings': 'Bookings',
  '/appointments': 'Appointments',
  '/inquiries': 'Inquiries',
  '/services': 'Services',
  '/customers': 'Customers',
  '/inbox': 'WhatsApp',
  '/broadcast': 'Broadcast',
  '/analytics': 'Analytics',
  '/knowledge': 'Knowledge',
  '/billing': 'Wallet & Billing',
  '/settings': 'Settings',
};

export function normalizeAppPath(pathname: string): string {
  return pathname.replace(/^\/app(?=\/|$)/, '') || '/';
}

export function resolvePageTitle(
  cleanPath: string,
  config: VerticalConfig,
  firstName: string,
  access?: { billing_mode?: string } | null,
): string {
  const isDashboard = cleanPath === '/' || cleanPath === '/dashboard';
  if (isDashboard) {
    return firstName ? `Assalam-o-Alaikum, ${firstName}` : 'Assalam-o-Alaikum';
  }
  const navMatch = config.navItems.find(
    (item) => cleanPath === item.href || cleanPath.startsWith(`${item.href}/`),
  );
  // A monthly restaurant has no wallet: its billing page is simply "Billing".
  if (access?.billing_mode === 'monthly' && (cleanPath === '/billing' || cleanPath.startsWith('/billing/'))) return 'Billing';
  return navMatch?.label ?? FALLBACK_PAGE_TITLES[cleanPath] ?? 'Dashboard';
}

export function getAccessibleNavItems(
  navItems: NavItemConfig[],
  userRole: string | undefined,
): NavItemConfig[] {
  const role = String(userRole || '').toLowerCase();
  return navItems.filter((item) => !item.roles || item.roles.includes(role));
}

/**
 * Picks up to 4 primary thumb-reach tabs for the mobile bottom bar:
 * Home (Overview) + top 3 operational/customer pages for the active vertical.
 */
export function getMobilePrimaryTabs(accessibleItems: NavItemConfig[]): NavItemConfig[] {
  const primaryPool = accessibleItems.filter(
    (item) => item.section === 'operations' || item.section === 'customers',
  );
  const overview = primaryPool.find((i) => i.href === '/dashboard');
  const preferredOrder = ['/orders', '/kitchen', '/bookings', '/appointments', '/products', '/customers', '/inbox', '/menu'];
  const rest = primaryPool
    .filter((i) => i.href !== '/dashboard')
    .sort((a, b) => {
      const ia = preferredOrder.indexOf(a.href);
      const ib = preferredOrder.indexOf(b.href);
      return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
    });

  return (overview ? [overview, ...rest] : rest).slice(0, 4);
}

export function isPrimaryMobileTabPath(
  cleanPath: string,
  navItems: NavItemConfig[],
  userRole: string | undefined,
): boolean {
  const primaryTabs = getMobilePrimaryTabs(getAccessibleNavItems(navItems, userRole));
  return primaryTabs.some((item) =>
    item.href === '/dashboard'
      ? cleanPath === '/' || cleanPath === '/dashboard'
      : cleanPath === item.href || cleanPath.startsWith(`${item.href}/`),
  );
}
