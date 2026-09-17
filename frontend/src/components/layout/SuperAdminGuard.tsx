import { Navigate, Outlet } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { authApi } from '../../api/auth.api';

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

  return children ? <>{children}</> : <Outlet />;
}
