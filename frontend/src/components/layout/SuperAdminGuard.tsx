import { Navigate, Outlet } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';

interface SuperAdminGuardProps {
  children?: React.ReactNode;
}

export function SuperAdminGuard({ children }: SuperAdminGuardProps) {
  const { currentUser } = useWorkspaceStore();

  if (!currentUser?.is_superadmin) {
    return <Navigate to="/dashboard" replace />;
  }

  return children ? <>{children}</> : <Outlet />;
}
