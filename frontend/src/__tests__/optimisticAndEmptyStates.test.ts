import { describe, it, expect } from 'vitest';
import { QueryClient } from '@tanstack/react-query';
import { patchCachedRow, restoreCachedLists } from '../lib/optimisticList';
import { buildHomeActions } from '../features/dashboard/homeModel';

describe('optimistic list rows', () => {
  it('patches the row in every cached list at once and puts the old lists back on failure', async () => {
    const qc = new QueryClient();
    qc.setQueryData(['menu-items', 'b1', 'all'], [{ id: 'a', isAvailable: true }, { id: 'b', isAvailable: true }]);
    qc.setQueryData(['menu-items', 'b1', 'cat_1'], [{ id: 'a', isAvailable: true }]);

    const snapshot = await patchCachedRow<{ id: string; isAvailable: boolean }>(qc, ['menu-items'], 'a', (row) => ({ ...row, isAvailable: false }));

    expect(qc.getQueryData(['menu-items', 'b1', 'all'])).toEqual([{ id: 'a', isAvailable: false }, { id: 'b', isAvailable: true }]);
    expect(qc.getQueryData(['menu-items', 'b1', 'cat_1'])).toEqual([{ id: 'a', isAvailable: false }]);

    restoreCachedLists(qc, snapshot);
    expect(qc.getQueryData(['menu-items', 'b1', 'all'])).toEqual([{ id: 'a', isAvailable: true }, { id: 'b', isAvailable: true }]);
    expect(qc.getQueryData(['menu-items', 'b1', 'cat_1'])).toEqual([{ id: 'a', isAvailable: true }]);
  });
});

describe('the WhatsApp row on Home', () => {
  it('asks a restaurant that never connected to connect, and one that dropped to reconnect', () => {
    const never = buildHomeActions([], [], false, Date.now(), new Set(), false).find((a) => a.id === 'whatsapp');
    expect(never).toMatchObject({ label: 'Connect your WhatsApp number', cta: 'Connect', tone: 'warning' });

    const dropped = buildHomeActions([], [], false, Date.now(), new Set(), true).find((a) => a.id === 'whatsapp');
    expect(dropped).toMatchObject({ label: 'WhatsApp is disconnected', cta: 'Reconnect', tone: 'danger' });
  });
});
