import { Navigate, useSearchParams } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { SettingsPage } from './SettingsPage';

const BILLING_TABS = ['billing', 'billing_usage'];
const SECTIONS = ['transactions', 'whatsapp', 'features'];

/**
 * The Settings route. Billing moved out of Settings into /billing for restaurants, so the old deep links
 * (/settings?tab=billing_usage, /settings?tab=billing, optionally with &section=) keep working by redirecting there. A user who may
 * not see billing is not redirected: Settings itself sends them to their profile, exactly as before.
 */
export function SettingsRoute() {
  const [params] = useSearchParams();
  const vertical = useWorkspaceStore((s) => s.currentWorkspace.vertical);
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  const tab = params.get('tab');
  if (vertical === 'restaurant' && tab && BILLING_TABS.includes(tab) && (role === 'owner' || role === 'manager')) {
    const section = params.get('section');
    return <Navigate to={section && SECTIONS.includes(section) ? `/billing?section=${section}` : '/billing'} replace />;
  }
  return <SettingsPage />;
}
