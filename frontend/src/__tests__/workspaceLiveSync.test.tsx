// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { createElement, type ReactNode } from 'react';
import { renderHook, waitFor, act } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { whatsappApi } from '../api/whatsapp.api';
import { workspaceApi } from '../api/workspace.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { useWhatsAppConnection } from '../hooks/useWhatsAppConnection';
import { useWorkspaceLiveSync, changedWorkspaceFields } from '../hooks/useWorkspaceLiveSync';

function wrapper(qc: QueryClient) {
  return ({ children }: { children: ReactNode }) => createElement(QueryClientProvider, { client: qc }, children);
}

describe('workspace copy stays in step without a page refresh', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    useWorkspaceStore.getState().setWorkspace({ id: 'biz-1', name: 'Diner', whatsappConnected: false } as any);
  });

  it('turns the sidebar WhatsApp flag on as soon as the live connection says connected', async () => {
    vi.spyOn(whatsappApi, 'getConnection').mockResolvedValue({ status: 'connected', connectedAt: '2026-12-30T10:00:00Z' } as any);
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    renderHook(() => useWhatsAppConnection(), { wrapper: wrapper(qc) });

    await waitFor(() => expect(useWorkspaceStore.getState().currentWorkspace.whatsappConnected).toBe(true));
  });

  it('copies what changed on the server into the store when the workspace is read again', async () => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const fetch = vi.spyOn(workspaceApi, 'getWorkspace').mockResolvedValue({ ...useWorkspaceStore.getState().currentWorkspace, aiEffectiveEnabled: false, aiDisabledReason: 'wallet' } as any);
    renderHook(() => useWorkspaceLiveSync(), { wrapper: wrapper(qc) });
    expect(fetch).not.toHaveBeenCalled(); // the copy from sign-in is used first, no extra request on open

    await act(async () => { await qc.refetchQueries({ queryKey: ['workspace-live', 'biz-1'] }); });
    await waitFor(() => expect((useWorkspaceStore.getState().currentWorkspace as any).aiDisabledReason).toBe('wallet'));
  });

  it('reports only the fields that differ', () => {
    const a = { id: 'x', name: 'A', features: { broadcast: true } } as any;
    expect(changedWorkspaceFields(a, { ...a, features: { broadcast: true } })).toEqual({});
    expect(changedWorkspaceFields(a, { ...a, name: 'B' })).toEqual({ name: 'B' });
  });
});
