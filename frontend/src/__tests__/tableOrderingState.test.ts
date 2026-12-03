import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import {
  activeTableQrCredentials,
  isPersistedActiveTable,
  normalizeTableOrderingResponse,
} from '../lib/tableOrderingState';

const settingsSource = readFileSync(
  new URL('../features/tables/TableOrderingPage.tsx', import.meta.url),
  'utf8',
);

describe('table ordering state truth', () => {
  it('keeps an empty backend response empty', () => {
    const snapshot = normalizeTableOrderingResponse({ enabled: false, tables: [] });

    expect(snapshot.tableNumbers).toEqual([]);
    expect(snapshot.qrCredentials).toEqual([]);
    expect(activeTableQrCredentials([], [], false)).toEqual([]);
  });

  it('does not fabricate credentials for an unsaved local table', () => {
    const snapshot = normalizeTableOrderingResponse({
      enabled: true,
      tables: [{ number: '1', tableToken: 'server-token', url: 'https://a.orderpilot.pk/?table=1&table_token=server-token' }],
    });

    expect(snapshot.tableNumbers).toEqual(['1']);
    expect(isPersistedActiveTable('1', snapshot.qrCredentials, true)).toBe(true);
    expect(isPersistedActiveTable('2', snapshot.qrCredentials, true)).toBe(false);
    expect(activeTableQrCredentials(snapshot.qrCredentials, ['1', '2'], true)).toEqual(snapshot.qrCredentials);
  });

  it('removes a removed local row from active QR display without fabricating a replacement', () => {
    const credentials = [{
      number: '1',
      tableToken: 'server-token',
      url: 'https://a.orderpilot.pk/?table=1&table_token=server-token',
    }];

    expect(activeTableQrCredentials(credentials, [], true)).toEqual([]);
    expect(isPersistedActiveTable('1', credentials, false)).toBe(false);
  });

  it('keeps save and active-state semantics authoritative', () => {
    expect(settingsSource).toContain('useState<string[]>([])');
    expect(settingsSource).toContain('normalizeTableOrderingResponse');
    expect(settingsSource).toContain('setTableQrList(snapshot.qrCredentials)');
    expect(settingsSource).toContain('Unsaved / Preview');
    expect(settingsSource).toContain('setTableSaveError(err.message');
    expect(settingsSource).not.toContain("['1', '2', '3', '4', '5', '6', '7', '8', '9', '10']");
  });
});
