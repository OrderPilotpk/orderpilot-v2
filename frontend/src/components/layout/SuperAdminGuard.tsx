import { Navigate, Outlet } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { authApi } from '../../api/auth.api';
import { TwoFactorSetupPage } from '../../features/auth/TwoFactorSetupPage';

interface SuperAdminGuardProps {
  children?: React.ReactNode;
}

export function SuperAdminGuard({ children }: SuperAdminGuardProps) {
  const { currentUser } = useWorkspaceStore();

  if (!authApi.isAuthenticated() || !currentUser?.id) {
    return <Navigate to="/login" replace />;
  }

  if (currentUser.is_superadmin === false) {
    return <Navigate to="/dashboard" replace />;
  }

  // The superadmin area stays closed until the authenticator app is set up.
  if (currentUser.two_factor_setup_required) {
    return <TwoFactorSetupPage />;
  }

  return children ? <>{children}</> : <Outlet />;
}
