import { Navigate, Outlet } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';

interface SuperAdminGuardProps {
  children?: React.ReactNode;
}

export function SuperAdminGuard({ children }: SuperAdminGuardProps) {
  const { currentUser } = useWorkspaceStore();

  // Redirect only if user explicitly exists and is NOT a superadmin
  if (currentUser && currentUser.is_superadmin === false) {
    return <Navigate to="/dashboard" replace />;
  }

  return children ? <>{children}</> : <Outlet />;
}
