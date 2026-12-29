import { useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import { workspaceApi } from '../api/workspace.api';
import { useWorkspaceStore } from '../store/workspace.store';
import type { Workspace } from '../types';

const LIVE_SYNC_MS = 60_000;

/** The fields of `next` that differ from `current`, so an unchanged poll does not re-render every screen. */
export function changedWorkspaceFields(current: Workspace, next: Workspace): Partial<Workspace> {
  const changed: Partial<Workspace> = {};
  (Object.keys(next) as Array<keyof Workspace>).forEach((key) => {
    if (JSON.stringify(current[key]) !== JSON.stringify(next[key])) (changed as Record<string, unknown>)[key] = next[key];
  });
  return changed;
}

/**
 * The workspace is loaded once when the app opens. Things that change on the server while the app stays open (a plan
 * approved, a wallet top-up, the AI paused, WhatsApp connected) would only show after a page refresh. This re-reads it
 * every minute while the tab is visible and when the owner comes back to the tab, and copies only what changed.
 */
export function useWorkspaceLiveSync() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const setWorkspace = useWorkspaceStore((s) => s.setWorkspace);
  const { data } = useQuery({
    queryKey: ['workspace-live', workspaceId],
    queryFn: workspaceApi.getWorkspace,
    enabled: Boolean(workspaceId),
    // The store already holds a fresh copy from sign-in, so the first read waits for the interval.
    initialData: () => useWorkspaceStore.getState().currentWorkspace,
    initialDataUpdatedAt: () => Date.now(),
    staleTime: 30_000,
    refetchInterval: LIVE_SYNC_MS,
    refetchOnWindowFocus: true,
  });

  useEffect(() => {
    if (!data) return;
    const current = useWorkspaceStore.getState().currentWorkspace;
    if (current.id !== data.id) return; // the owner switched restaurant while this read was in flight
    const changed = changedWorkspaceFields(current, data);
    if (Object.keys(changed).length > 0) setWorkspace(changed);
  }, [data, setWorkspace]);
}
