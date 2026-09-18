import { useEffect, useState } from 'react';
import { Navigate, useLocation, Outlet } from 'react-router-dom';
import { authApi } from '../../api/auth.api';
import { workspaceApi } from '../../api/workspace.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { RouteLoadingFallback } from '../shared/RouteLoadingFallback';

interface AuthGuardProps {
  children?: React.ReactNode;
}

export function AuthGuard({ children }: AuthGuardProps) {
  const location = useLocation();
  const [isChecking, setIsChecking] = useState(true);
  const [isAuthenticated, setIsAuthenticated] = useState<boolean>(() => authApi.isAuthenticated());
  const { setUser, setWorkspace, clearAuth } = useWorkspaceStore();

  useEffect(() => {
    let isMounted = true;

    async function verifySession() {
      if (!authApi.isAuthenticated()) {
        if (isMounted) {
          setIsAuthenticated(false);
          setIsChecking(false);
        }
        return;
      }

      try {
        const me = await authApi.me();
        if (!isMounted) return;

        setUser({
          id: me.user.id,
          name: me.user.name,
          email: me.user.email,
          role: me.user.role,
          avatarUrl: me.user.avatarUrl,
          is_superadmin: me.user.is_superadmin,
        });

        if (me.businesses && me.businesses.length > 0) {
          const storedBizId = authApi.getBusinessId();
          const activeBiz = me.businesses.find((b) => b.id === storedBizId) || me.businesses[0];

          if (activeBiz) {
            localStorage.setItem('orderpilot_business_id', activeBiz.id);
            setWorkspace({
              id: activeBiz.id,
              name: activeBiz.name,
              vertical: activeBiz.type,
              currency: activeBiz.currency || 'PKR',
              features: activeBiz.features || { broadcast: false },
            });

            try {
              const fullWs = await workspaceApi.getWorkspace();
              if (isMounted && fullWs) {
                setWorkspace(fullWs);
              }
            } catch {
              // Keep basic workspace settings if full fetch is unavailable
            }
          }
        }

        setIsAuthenticated(true);
      } catch (err) {
        if (!isMounted) return;
        // Token is invalid or expired
        localStorage.removeItem('orderpilot_token');
        localStorage.removeItem('orderpilot_business_id');
        clearAuth();
        setIsAuthenticated(false);
      } finally {
        if (isMounted) {
          setIsChecking(false);
        }
      }
    }

    verifySession();

    return () => {
      isMounted = false;
    };
  }, [setUser, setWorkspace, clearAuth]);

  if (isChecking) {
    return <RouteLoadingFallback />;
  }

  if (!isAuthenticated) {
    return <Navigate to="/login" replace state={{ from: location.pathname }} />;
  }

  return children ? <>{children}</> : <Outlet />;
}
