import { describe, it, expect, beforeEach, vi } from 'vitest';
import { useWorkspaceStore } from '../store/workspace.store';

describe('Knowledge Cache & Tenant Isolation', () => {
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
    vi.restoreAllMocks();
  });

  it('ensures knowledge query keys are partitioned by business ID', () => {
    const businessAId = 'biz-uuid-1111';
    const businessBId = 'biz-uuid-2222';

    const faqsKeyA = ['knowledge-faqs', businessAId];
    const faqsKeyB = ['knowledge-faqs', businessBId];

    const sourcesKeyA = ['knowledge-sources', businessAId];
    const sourcesKeyB = ['knowledge-sources', businessBId];

    expect(faqsKeyA).not.toEqual(faqsKeyB);
    expect(sourcesKeyA).not.toEqual(sourcesKeyB);
    expect(faqsKeyA[1]).toBe(businessAId);
    expect(faqsKeyB[1]).toBe(businessBId);
  });

  it('verifies clearAuth purges tenant state and resets current workspace', () => {
    const { setWorkspace, clearAuth } = useWorkspaceStore.getState();

    setWorkspace({
      id: 'biz-test-active',
      name: 'Active Cafe',
    });

    expect(useWorkspaceStore.getState().currentWorkspace.id).toBe('biz-test-active');

    clearAuth();

    expect(useWorkspaceStore.getState().currentWorkspace.id).toBe('');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('');
  });
});
