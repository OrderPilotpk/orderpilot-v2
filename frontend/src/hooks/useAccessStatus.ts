import { useCallback } from 'react';
import { authApi } from '../api/auth.api';
import { selectCurrentAccess, useWorkspaceStore } from '../store/workspace.store';

/**
 * The access status of the restaurant that is open now, plus a way to re-read it from /auth/me.
 * It is null when the backend did not report one, so callers fail safe instead of guessing a billing mode or a funded wallet.
 */
export function useAccessStatus() {
  const access = useWorkspaceStore(selectCurrentAccess);
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const setBusinesses = useWorkspaceStore((s) => s.setBusinesses);

  const refresh = useCallback(async () => {
    const me = await authApi.me();
    // Only apply the answer if the same restaurant is still open (the user may have switched while it was loading).
    if (useWorkspaceStore.getState().currentWorkspace.id === workspaceId) {
      setBusinesses(me.businesses);
    }
  }, [workspaceId, setBusinesses]);

  return { access, refresh };
}
