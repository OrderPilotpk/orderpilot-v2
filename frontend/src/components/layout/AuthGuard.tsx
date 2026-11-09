import { useEffect, useState } from 'react';
import { Navigate, useLocation, Outlet } from 'react-router-dom';
import { authApi } from '../../api/auth.api';
import { workspaceApi } from '../../api/workspace.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { RouteLoadingFallback } from '../shared/RouteLoadingFallback';

interface AuthGuardProps {
  children?: React.ReactNode;
}

const VALID_VERTICALS = ['restaurant', 'salon', 'ecommerce', 'clinic', 'agency', 'other'];

export function AuthGuard({ children }: AuthGuardProps) {
  const location = useLocation();
  const [isChecking, setIsChecking] = useState(true);
  const {
    workspaceStatus,
    workspaceError,
    setWorkspaceStatus,
    setUser,
    setWorkspace,
    setBusinesses,
    clearAuth,
  } = useWorkspaceStore();

  const isAuthed = authApi.isAuthenticated();

  const verifySession = async () => {
    if (!authApi.isAuthenticated()) {
      setWorkspaceStatus('idle');
      setIsChecking(false);
      return;
    }

    setWorkspaceStatus('loading');
    setIsChecking(true);

    try {
      const me = await authApi.me();

      setUser({
        id: me.user.id,
        name: me.user.name,
        email: me.user.email,
        role: me.user.role,
        avatarUrl: me.user.avatarUrl,
        is_superadmin: me.user.is_superadmin,
        two_factor_setup_required: me.user.two_factor_setup_required,
      });

      const isImpersonating = localStorage.getItem('orderpilot_impersonating_from_admin') === 'true';

      if (me.user.is_superadmin && !isImpersonating) {
        // Platform-level Super Admin (not impersonating a tenant store)
        localStorage.removeItem('orderpilot_business_id');
        localStorage.removeItem('orderpilot_impersonated_business_name');
        setWorkspaceStatus('ready');
        setIsChecking(false);
        return;
      }

      if (me.businesses && me.businesses.length > 0) {
        setBusinesses(me.businesses);
        const storedBizId = authApi.getBusinessId();
        const activeBiz = me.businesses.find((b) => b.id === storedBizId) || me.businesses[0];

        if (activeBiz) {
          localStorage.setItem('orderpilot_business_id', activeBiz.id);
          if (activeBiz.role) {
            setUser({ role: activeBiz.role as any });
          }
          setWorkspace({
            id: activeBiz.id,
            name: activeBiz.name,
            vertical: activeBiz.type,
            currency: activeBiz.currency || 'PKR',
            features: activeBiz.features || { broadcast: false },
          });
        }
      }

      // Fetch full canonical workspace before allowing AppShell or dashboard to render
      const ws = await workspaceApi.getWorkspace();

      if (!VALID_VERTICALS.includes(ws.vertical)) {
        setWorkspaceStatus('error', `Invalid business vertical configured: "${ws.vertical}"`);
        setIsChecking(false);
        return;
      }

      setWorkspace(ws);
      setWorkspaceStatus('ready');
    } catch (err: any) {
      const errCode = err?.code || err?.errorCode;
      // TRIAL_EXPIRED is not terminal here: it shows the recoverable error screen below (retry / sign out) rather than logging out.
      const TERMINAL_AUTH_CODES = [
        'BUSINESS_SUSPENDED',
        'REGISTRATION_PENDING',
        'REGISTRATION_REJECTED',
        'FORBIDDEN_WORKSPACE',
      ];
      const isTerminalAuthError =
        err?.status === 401 ||
        err?.statusCode === 401 ||
        !authApi.isAuthenticated() ||
        ((err?.status === 403 || err?.statusCode === 403) && TERMINAL_AUTH_CODES.includes(errCode));

      if (isTerminalAuthError) {
        localStorage.removeItem('orderpilot_token');
        localStorage.removeItem('orderpilot_business_id');
        localStorage.removeItem('orderpilot_impersonating_from_admin');
        localStorage.removeItem('orderpilot_impersonated_business_name');
        clearAuth();
      } else {
        setWorkspaceStatus('error', err?.message || 'Failed to load workspace. Please try again.');
      }
    } finally {
      setIsChecking(false);
    }
  };

  useEffect(() => {
    if (authApi.isAuthenticated()) {
      verifySession();
    } else {
      setIsChecking(false);
    }

    const handleStorageChange = (e: StorageEvent) => {
      if (e.key === 'orderpilot_session_active' && !e.newValue) {
        clearAuth();
      }
    };
    window.addEventListener('storage', handleStorageChange);
    return () => window.removeEventListener('storage', handleStorageChange);
  }, [setUser, setWorkspace, setWorkspaceStatus, setBusinesses, clearAuth]);

  if (!isAuthed) {
    return <Navigate to="/login" replace state={{ from: location.pathname }} />;
  }

  if (isChecking || workspaceStatus === 'loading') {
    return <RouteLoadingFallback />;
  }

  if (workspaceStatus === 'error') {
    return (
      <div className="min-h-screen flex items-center justify-center bg-brand-bg p-4">
        <div className="max-w-md w-full bg-white rounded-2xl border border-red-200 p-6 shadow-sm text-center space-y-4">
          <div className="w-12 h-12 bg-red-50 text-red-600 rounded-full flex items-center justify-center mx-auto text-xl font-bold">
            !
          </div>
          <div>
            <h2 className="text-lg font-bold text-slate-900">Workspace Configuration Error</h2>
            <p className="text-sm text-slate-600 mt-1">{workspaceError || 'Unable to load workspace configuration.'}</p>
          </div>
          <div className="flex gap-2 justify-center pt-2">
            <button
              onClick={() => verifySession()}
              className="px-4 py-2 bg-[#16A34A] text-white rounded-xl text-sm font-semibold hover:bg-[#15803D] transition-colors"
            >
              Retry
            </button>
            <button
              onClick={() => {
                clearAuth();
              }}
              className="px-4 py-2 border border-slate-200 text-slate-700 rounded-xl text-sm font-semibold hover:bg-slate-50 transition-colors"
            >
              Sign Out
            </button>
          </div>
        </div>
      </div>
    );
  }

  return children ? <>{children}</> : <Outlet />;
}
