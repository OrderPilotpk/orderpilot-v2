import { describe, it, expect, beforeEach, vi } from 'vitest';
import { authApi } from '../api/auth.api';
import { useWorkspaceStore } from '../store/workspace.store';

describe('AuthGuard & Redirection Flow', () => {
  let store: Record<string, string> = {};

  beforeEach(() => {
    store = {};
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => store[key] ?? null,
      setItem: (key: string, value: string) => {
        store[key] = value;
      },
      removeItem: (key: string) => {
        delete store[key];
      },
      clear: () => {
        store = {};
      },
    });
    useWorkspaceStore.getState().clearAuth();
    vi.restoreAllMocks();
  });

  it('authApi.isAuthenticated returns false when token is absent', () => {
    expect(authApi.isAuthenticated()).toBe(false);
  });

  it('authApi.isAuthenticated returns true when token is set', () => {
    localStorage.setItem('orderpilot_token', 'valid_test_token');
    expect(authApi.isAuthenticated()).toBe(true);
  });

  it('clearAuth removes token and resets workspace status to idle', () => {
    localStorage.setItem('orderpilot_token', 'valid_test_token');
    useWorkspaceStore.getState().setWorkspaceStatus('ready');
    
    expect(authApi.isAuthenticated()).toBe(true);

    useWorkspaceStore.getState().clearAuth();

    expect(authApi.isAuthenticated()).toBe(false);
    expect(useWorkspaceStore.getState().workspaceStatus).toBe('idle');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('');
  });
});
